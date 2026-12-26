"""Run with python -m unittest discover -s tests/Integration -p test_pdf_redaction.py."""
import os
from pathlib import Path
import sys
import tempfile
import unittest
from unittest.mock import patch

import pymupdf as fitz

sys.path.insert(0, str(Path(__file__).resolve().parents[2] / "app/Lib/Pii/bin"))
import redact_pdf


class PdfRedactionTest(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.src = Path(tmp.name) / "original.pdf"
        self.dst = Path(tmp.name) / "candidate.pdf"
        with fitz.open() as template:
            page = template.new_page(width=600, height=300)
            for i, line in enumerate([
                "Taotlus dokumendiregistrile",
                "Mari Maasikas elab linnas.",
                "Tere tulemast! Õunad ja pärnad kasvavad õues.",
                "Tallinn, Eesti 2026",
            ]):
                page.insert_text((32, 52 + i * 56), line, fontsize=20)
            png = page.get_pixmap(dpi=200).tobytes()

        with fitz.open() as doc:
            for mixed in (False, True):
                page = doc.new_page(width=600, height=400)
                if mixed:
                    page.insert_text((32, 50), "Native title Mari Maasikas", fontsize=20)
                page.insert_image(fitz.Rect(0, 100, 600, 400), stream=png)
            doc.save(self.src)

    def test_scans_and_mixed_pages_remove_text_and_underlying_pixels(self):
        result = redact_pdf.redact(self.src, self.dst, ["Mari Maasikas", "Õunad ja pärnad", "Elsewhere"])
        self.assertTrue(result["verified"])
        self.assertEqual(result["hits"], {"Mari Maasikas": 3, "Õunad ja pärnad": 2, "Elsewhere": 0})
        # Inspect the underlying raster separately from the visible black overlay.
        name_region = fitz.Rect(32, 90, 165, 110) * fitz.Matrix(200 / 72, 200 / 72)
        with fitz.open(self.src) as src:
            original = fitz.Pixmap(src, src[0].get_images()[0][0])
            self.assertLess(original.color_topusage(clip=name_region)[0], 0.95)
        with fitz.open(self.dst) as doc:
            self.assertIn("Native title", doc[1].get_text())
            for page in doc:
                self.assertNotIn("Maasikas", page.get_text())
                text = redact_pdf.ocr_page(page).extractText()
                self.assertNotIn("Maasikas", text)
                self.assertNotIn("pärnad", text)
                self.assertIn("Tallinn", text)
                raster = fitz.Pixmap(doc, page.get_images()[0][0])
                self.assertEqual(raster.color_topusage(clip=name_region)[0], 1)

    def test_reopening_rejects_surviving_pixels_even_when_the_tool_reports_success(self):
        # Simulate annotation processing reporting success without removing anything.
        with patch.object(fitz.Page, "add_redact_annot"), patch.object(fitz.Page, "apply_redactions", return_value=True):
            with self.assertRaisesRegex(RuntimeError, "verification failed on page 1"):
                redact_pdf.redact(self.src, self.dst, ["Mari Maasikas"])

    def test_an_unapplied_annotation_cannot_mask_a_scan_during_verification(self):
        with patch.object(fitz.Page, "apply_redactions", return_value=True):
            with self.assertRaisesRegex(RuntimeError, "Unapplied redaction on page 1"):
                redact_pdf.redact(self.src, self.dst, ["Mari Maasikas"])

    def test_missing_language_data_cannot_pass_verification(self):
        with patch.dict(os.environ, {"TESSDATA_PREFIX": str(self.src.parent)}):
            with self.assertRaisesRegex(RuntimeError, "Missing Tesseract"):
                redact_pdf.redact(self.src, self.dst, ["Mari Maasikas"])

    def test_text_only_pdf_does_not_require_tesseract(self):
        with fitz.open() as doc:
            doc.new_page().insert_text((32, 50), "Keep this title. Mari Maasikas")
            doc.save(self.src)
        with patch.object(redact_pdf, "ocr_page", side_effect=AssertionError("unexpected OCR")):
            result = redact_pdf.redact(self.src, self.dst, ["Mari Maasikas"])
        self.assertEqual(result["hits"]["Mari Maasikas"], 1)
        with fitz.open(self.dst) as doc:
            self.assertIn("Keep this title", doc[0].get_text())
            self.assertNotIn("Maasikas", doc[0].get_text())
