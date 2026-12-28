"""Private, one-based page evidence. Coordinates are in displayed page points."""
import csv
import io
import json
import subprocess
import sys
from pathlib import Path

import pymupdf as fitz


def native(page):
    text = page.get_text()
    words = []
    for *box, token, _, _, _ in page.get_text("words"):
        words.append({"text": token, "bbox": list(fitz.Rect(box) * page.rotation_matrix)})
    # A digital letterhead does not rule out a scanned body below it.
    needs_ocr = bool(page.get_image_info()) or not text.strip()
    return {"text": text, "status": "needs_ocr" if needs_ocr else "ok", "words": words}


def recognize(page, languages):
    pixmap = page.get_pixmap(dpi=300, colorspace=fitz.csGRAY)
    result = subprocess.run(
        ["tesseract", "stdin", "stdout", "-l", languages, "tsv"],
        input=pixmap.tobytes("png"), capture_output=True, timeout=120, check=True,
    )
    sx, sy = page.rect.width / pixmap.width, page.rect.height / pixmap.height
    words, lines = [], {}
    stream = io.StringIO(result.stdout.decode("utf-8"))
    for row in csv.DictReader(stream, delimiter="\t", quoting=csv.QUOTE_NONE):
        if row["level"] != "5" or not row["text"].strip():
            continue
        x, y, w, h = (int(row[key]) for key in ("left", "top", "width", "height"))
        words.append({
            "text": row["text"], "confidence": float(row["conf"]) / 100,
            "bbox": [x * sx, y * sy, (x + w) * sx, (y + h) * sy],
        })
        key = (row["block_num"], row["par_num"], row["line_num"])
        lines.setdefault(key, []).append(row["text"])
    text = "\n".join(" ".join(line) for line in lines.values())
    return {
        "text": text, "status": "ok" if text else "empty", "words": words,
        "language": languages, "ocr": True,
    }


def read(path, pages, languages):
    if languages:
        installed = subprocess.run(
            ["tesseract", "--list-langs"], capture_output=True, check=True, timeout=10,
        ).stdout.decode().splitlines()
        if not set(languages.split("+")).issubset(installed):
            raise ValueError("Missing OCR language data")
    with fitz.open(path) as source:
        if source.is_encrypted or not source.page_count:
            raise ValueError("Unreadable source")
        if Path(path).suffix.lower() == ".pdf" and not source.is_pdf:
            raise ValueError("Expected PDF")
        indices = pages or range(1, source.page_count + 1)
        if any(i < 1 or i > source.page_count for i in indices):
            raise ValueError("Invalid page selection")
        results = {}
        for number in indices:
            page = source[number - 1]
            try:
                results[number] = recognize(page, languages) if languages else native(page)
            except Exception:
                results[number] = {"text": "", "status": "failed", "words": []}
        return {"count": source.page_count, "pages": results}


if __name__ == "__main__":
    print(json.dumps(read(sys.argv[1], json.loads(sys.argv[2]), sys.argv[3])))
