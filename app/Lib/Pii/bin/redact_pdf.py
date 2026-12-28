#!/usr/bin/env python3
"""Redact a PDF or independently recheck a private candidate.

    redact_pdf.py <input.pdf> <output.pdf> <forms.json>
    redact_pdf.py --verify <candidate.pdf> <request.json>

Verification uses the saved page geometry and target regions. A black rectangle
in the rendered page alone says nothing about pixels in its underlying images.
"""
import json
import os
from pathlib import Path
import re
import sys
import unicodedata

import pymupdf as fitz


def normalize(text):
    return " ".join(unicodedata.normalize("NFC", text)
                    .replace("\u200b", " ").replace("\ufeff", " ").split())


def matches(text, surface, kind):
    """Same boundaries as SurfaceMatcher.php; both use the shared corpus."""
    needle = normalize(surface)
    if not needle:
        raise ValueError("Empty match")
    email = re.fullmatch(r"[^\s@]+@[^\s@]+\.[^\s@]+", needle)
    tolerant = kind == "name" and (" " in needle or len(needle) >= 6)

    def continues(first, second):
        a, b = unicodedata.category(first)[0], unicodedata.category(second)[0]
        return a == b and a in "LN"

    def name_part(char):
        category = unicodedata.category(char)
        return category[0] in "LNM" or category == "Pd" or char in "'’"

    results = []
    pos = 0
    while (start := text.find(needle, pos)) >= 0:
        end = start + len(needle)
        pos = start + 1
        if kind == "exact_name":
            if (start and name_part(text[start - 1])) or (end < len(text) and name_part(text[end])):
                continue
        elif email:
            while start and (text[start - 1].isalnum() or text[start - 1] in "._%+-"):
                start -= 1
        else:
            if start and continues(needle[0], text[start - 1]):
                continue
            if tolerant and needle[-1].isalpha():
                while end < len(text) and unicodedata.category(text[end]) == "Ll":
                    end += 1
            if end < len(text) and continues(needle[-1], text[end]):
                continue
        results.append((start, end))
        pos = end
    return results


def specifications(strings):
    # Plain strings remain supported for stand-alone callers.
    return {entry: "identifier" for entry in strings if isinstance(entry, str)} | {
        entry["surface"]: entry.get("kind", "identifier")
        for entry in strings if isinstance(entry, dict)
    }


def ocr_page(page):
    languages = os.environ.get("PII_OCR_LANGUAGES", "est+eng")
    tessdata = fitz.get_tessdata()
    for language in languages.split("+"):
        if not (Path(tessdata) / f"{language}.traineddata").is_file():
            raise RuntimeError(f"Missing Tesseract language data for {language}")
    return page.get_textpage_ocr(
        full=True, language=languages, dpi=300, tessdata=tessdata,
        flags=fitz.TEXT_DEHYPHENATE,
    )


def positioned_text(layer):
    """Index normalized offsets back to the original glyphs, including wraps."""
    chars, boxes = [], []
    for block in layer.extractRAWDICT()["blocks"]:
        for line in block.get("lines", []):
            for span in line["spans"]:
                for char in span["chars"]:
                    bounds = fitz.Rect(char["bbox"])
                    for value in char["c"]:
                        if not normalize(value):
                            if chars and chars[-1] != " ":
                                chars.append(" ")
                                boxes.append(None)
                        elif chars and boxes[-1] and unicodedata.combining(value):
                            pair = normalize(chars[-1] + value)
                            if len(pair) == 1:
                                chars[-1] = pair
                                boxes[-1] |= bounds
                            else:
                                chars.append(value)
                                boxes.append(bounds)
                        else:
                            chars.append(value)
                            boxes.append(bounds)
            if chars and chars[-1] != " ":
                chars.append(" ")
                boxes.append(None)
    return "".join(chars), boxes


def targets(layer, forms, scan):
    text, boxes = positioned_text(layer)
    words = [fitz.Rect(w[:4]) for w in layer.extractWORDS()] if scan else []
    regions, counts = [], {}
    for surface, kind in forms.items():
        spans = matches(text, surface, kind)
        counts[surface] = len(spans)
        for start, end in spans:
            # One box per token. Never bridge the middle of a wrapped line.
            for token in re.finditer(r"\S+", text[start:end]):
                rect = fitz.Rect()
                for box in boxes[start + token.start():start + token.end()]:
                    rect |= box
                if rect.is_empty:
                    raise RuntimeError("Cannot locate matched glyphs")
                if scan:
                    # OCR positions within a word are inferred, not measured.
                    for bounds in words:
                        if rect.intersects(bounds):
                            rect |= bounds
                    rect += (-2, -2, 2, 2)
                regions.append(list(rect))
    return counts, regions


def redact_page(page, forms, hits):
    native = page.get_textpage(flags=fitz.TEXT_DEHYPHENATE)
    counts, regions = targets(native, forms, False)
    # Native text, an incomplete invisible OCR layer and a scan can coexist.
    if page.get_image_info() or not native.extractText().strip() or page.get_drawings():
        scanned, boxes = targets(ocr_page(page), forms, True)
        regions.extend(boxes)
        for key in counts:
            counts[key] = max(counts[key], scanned[key])
    for key in counts:
        hits[key] += counts[key]
    for rect in regions:
        page.add_redact_annot(fitz.Rect(rect), fill=(0, 0, 0))
    if regions and not page.apply_redactions(images=fitz.PDF_REDACT_IMAGE_PIXELS):
        raise RuntimeError(f"Could not apply redactions on page {page.number + 1}")
    return {"size": list(page.rect), "rotation": page.rotation, "regions": regions}


class PixelFailure(RuntimeError):
    def __init__(self, pages):
        super().__init__("Could not verify removal of underlying pixels")
        self.pages = pages


def clean_pixels(page, regions):
    """Check the decoded XObjects, not the composite page rendering."""
    if not regions:
        return True
    images = page.get_image_info(xrefs=True)
    # A hidden resource or a soft mask can itself hold the original image.
    displayed = {im["xref"] for im in images}
    if any(im[0] not in displayed or im[1] for im in page.get_images(full=True)):
        return False

    for image in images:
        bounds = fitz.Rect(image["bbox"])
        transform = fitz.Matrix(image["transform"])
        # Inline images, skew, degenerate transforms and alpha masks must
        # be flattened if we cannot establish the exact sanitized pixels.
        if not image["xref"] or not transform.is_rectilinear or abs(transform.a * transform.d - transform.b * transform.c) < 1e-8:
            return False
        pixels = None
        for rect in regions:
            target = fitz.Rect(rect) & bounds
            if target.is_empty:
                continue
            if pixels is None:
                pixels = fitz.Pixmap(page.parent, image["xref"])
            if pixels.alpha:
                return False
            # PDF image transforms map the unit square into page space.
            clip = target * ~transform * fitz.Matrix(pixels.width, pixels.height)
            # Round inward at antialiased edges only.
            clip = (clip + (1, 1, -1, -1)).irect & pixels.irect
            if clip.is_empty or pixels.color_topusage(clip=clip)[0] < 1:
                return False
    return True


def verify_pdf(path, strings, evidence):
    forms = specifications(strings)
    if not evidence:
        raise RuntimeError("Missing target regions")
    unsafe = []
    with fitz.open(path) as output:
        if not output.is_pdf or output.is_encrypted or output.page_count != len(evidence):
            raise RuntimeError("Invalid output PDF or changed page count")
        for page in output:
            item = evidence[page.number]
            if list(page.rect) != item["size"] or page.rotation != item["rotation"]:
                raise RuntimeError("Changed page dimensions or orientation")
            if any(page.annots(types=[fitz.PDF_ANNOT_REDACT])):
                raise RuntimeError(f"Unapplied redaction on page {page.number + 1}")
            for layer in (page.get_textpage(flags=fitz.TEXT_DEHYPHENATE), ocr_page(page)):
                text = normalize(layer.extractText())
                if any(matches(text, s, kind) for s, kind in forms.items()):
                    raise RuntimeError(f"Redaction verification failed on page {page.number + 1}")
            if not clean_pixels(page, item["regions"]):
                unsafe.append(page.number)
    if unsafe:
        raise PixelFailure(unsafe)
    return {"verified": True, "pages": len(evidence)}


def rebuild(path, evidence, pages):
    """Replace suspect pages entirely. Never copy their content or resources."""
    with fitz.open(path) as src, fitz.open() as out:
        for page in src:
            if page.number not in pages:
                out.insert_pdf(src, from_page=page.number, to_page=page.number)
                continue
            rotation = page.rotation
            page.set_rotation(0)
            pix = page.get_pixmap(dpi=300, alpha=False, annots=False)
            for box in evidence[page.number]["regions"]:
                target = fitz.Rect(box) * fitz.Matrix(300 / 72, 300 / 72)
                pix.set_rect(target.irect, (0, 0, 0))
            replacement = out.new_page(width=page.rect.width, height=page.rect.height)
            replacement.insert_image(replacement.rect, pixmap=pix, keep_proportion=False)
            replacement.set_rotation(rotation)
        sanitized = out.tobytes(garbage=4, deflate=True, clean=True)
    Path(path).write_bytes(sanitized)


def redact(src, dst, strings):
    forms = specifications(strings)
    hits = dict.fromkeys(forms, 0)
    with fitz.open(src) as doc:
        if not doc.is_pdf or doc.is_encrypted or not doc.page_count:
            raise RuntimeError("Invalid or encrypted PDF")
        evidence = [redact_page(page, forms, hits) for page in doc]
        doc.scrub(
            attached_files=True, embedded_files=True, hidden_text=True,
            javascript=True, metadata=True, redactions=False, reset_fields=True,
            reset_responses=True, thumbnails=True, xml_metadata=True,
        )
        doc.save(dst, garbage=4, deflate=True, clean=True)
    rebuilt = []
    try:
        verify_pdf(dst, strings, evidence)
    except PixelFailure as failure:
        rebuilt = failure.pages
        rebuild(dst, evidence, rebuilt)
        verify_pdf(dst, strings, evidence)
    return {"hits": hits, "pages": len(evidence), "verified": True,
            "evidence": evidence, "rebuilt": rebuilt}


if __name__ == "__main__":
    if len(sys.argv) != 4:
        sys.exit(__doc__)
    try:
        with open(sys.argv[3], encoding="utf-8") as fh:
            data = json.load(fh)
        if sys.argv[1] == "--verify":
            result = verify_pdf(sys.argv[2], data["forms"], data["evidence"])
        else:
            result = redact(sys.argv[1], sys.argv[2], data)
        print(json.dumps(result, ensure_ascii=False))
    except Exception as exc:
        sys.exit(f"PDF redaction failed: {exc}")
