#!/usr/bin/env python3
"""Redact a PDF and verify the saved copy before reporting success.

    redact_pdf.py <input.pdf> <output.pdf> <forms.json>

The forms file is a JSON array of strings for the whole document. The
caller compares hit counts against each file's original extraction.
"""
import json
import os
from pathlib import Path
import sys
import unicodedata

import pymupdf as fitz


def normalize(text):
    return " ".join(unicodedata.normalize("NFKC", text).replace("\u200b", " ").split())


def ocr_page(page):
    languages = os.environ.get("PII_OCR_LANGUAGES", "est+eng")
    tessdata = fitz.get_tessdata()
    # Tesseract otherwise accepts a partially installed language set.
    for language in languages.split("+"):
        if not (Path(tessdata) / f"{language}.traineddata").is_file():
            raise RuntimeError(f"Missing Tesseract language data for {language}")
    return page.get_textpage_ocr(
        full=True, language=languages, dpi=300, tessdata=tessdata,
        flags=fitz.TEXT_DEHYPHENATE,
    )


def redact_page(page, forms, hits):
    native = page.get_textpage(flags=fitz.TEXT_DEHYPHENATE)
    text = normalize(native.extractText()).casefold()
    # A digital header or an incomplete invisible OCR layer can coexist
    # with a scan. Search the rendered page independently in either case.
    scan = ocr_page(page) if page.get_image_info() or not text else None
    scan_text = normalize(scan.extractText()).casefold() if scan else ""
    words = scan.extractWORDS() if scan else []
    boxes = []
    for form, needle in forms.items():
        native_boxes = page.search_for(needle, textpage=native)
        scan_boxes = page.search_for(needle, textpage=scan) if scan else []
        boxes.extend(native_boxes)
        for rect in scan_boxes:
            # Tesseract infers individual character positions within a word.
            # Cover complete matching words and a small border around the ink.
            expanded = fitz.Rect(rect)
            for word in words:
                bounds = fitz.Rect(word[:4])
                if rect.intersects(bounds):
                    expanded |= bounds
            boxes.append(expanded + (-2, -2, 2, 2))

        # A match split across lines can have several rectangles. A digital
        # word visible in the scan also counts only once.
        key = needle.casefold()
        hits[form] += max(
            max(1, text.count(key)) if native_boxes else 0,
            max(1, scan_text.count(key)) if scan_boxes else 0,
        )

    for rect in boxes:
        page.add_redact_annot(rect, fill=(0, 0, 0))
    if boxes and not page.apply_redactions(images=fitz.PDF_REDACT_IMAGE_PIXELS):
        raise RuntimeError(f"Could not apply redactions on page {page.number + 1}")
    return scan is not None


def verify_pdf(path, forms, page_count, scanned):
    # Reopen the serialized bytes and run OCR again. Never reuse the input's
    # text pages or infer success from the number of annotations applied.
    with fitz.open(path) as output:
        if not output.is_pdf or output.page_count != page_count:
            raise RuntimeError("Invalid output PDF or changed page count")
        for page in output:
            # Pending annotations can obscure the scan during verification
            # while leaving its pixels available in the PDF.
            if any(page.annots(types=[fitz.PDF_ANNOT_REDACT])):
                raise RuntimeError(f"Unapplied redaction on page {page.number + 1}")
            layers = [page.get_textpage(flags=fitz.TEXT_DEHYPHENATE)]
            if page.number in scanned:
                layers.append(ocr_page(page))
            for layer in layers:
                text = normalize(layer.extractText()).casefold()
                for needle in forms.values():
                    if needle.casefold() in text or page.search_for(needle, textpage=layer):
                        raise RuntimeError(f"Redaction verification failed on page {page.number + 1}")


def redact(src, dst, strings):
    forms = {s: normalize(s) for s in strings if normalize(s)}
    hits = dict.fromkeys(forms, 0)
    scanned = set()
    with fitz.open(src) as doc:
        if not doc.is_pdf or doc.is_encrypted or not doc.page_count:
            raise RuntimeError("Invalid or encrypted PDF")
        page_count = doc.page_count
        for page in doc:
            if redact_page(page, forms, hits):
                scanned.add(page.number)
        doc.scrub(
            attached_files=True, embedded_files=True, hidden_text=True,
            javascript=True, metadata=True, redactions=False, reset_fields=True,
            reset_responses=True, thumbnails=True, xml_metadata=True,
        )
        doc.save(dst, garbage=4, deflate=True, clean=True)

    verify_pdf(dst, forms, page_count, scanned)
    return {"hits": hits, "pages": page_count, "verified": True}


if __name__ == "__main__":
    if len(sys.argv) != 4:
        sys.exit(__doc__)
    try:
        with open(sys.argv[3], encoding="utf-8") as fh:
            result = redact(sys.argv[1], sys.argv[2], json.load(fh))
        print(json.dumps(result, ensure_ascii=False))
    except Exception as exc:
        sys.exit(f"PDF redaction failed: {exc}")
