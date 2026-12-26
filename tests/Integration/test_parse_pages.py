"""Private page coverage, selected OCR and coordinates using synthetic documents."""
import importlib.util
import tempfile
import unittest
from pathlib import Path

import pymupdf as fitz

MODULE = Path(__file__).parents[2] / "app/Infrastructure/Parsing/read_pages.py"
spec = importlib.util.spec_from_file_location("read_pages", MODULE)
reader = importlib.util.module_from_spec(spec)
spec.loader.exec_module(reader)


class ParsePageTest(unittest.TestCase):
    def setUp(self):
        temp = tempfile.TemporaryDirectory()
        self.addCleanup(temp.cleanup)
        self.document = Path(temp.name) / "mixed.pdf"
        self.image = Path(temp.name) / "scan.png"
        with fitz.open() as scan:
            page = scan.new_page(width=400, height=180)
            page.insert_text((55, 85), "Mari Maasikas", fontsize=32)
            page.get_pixmap(dpi=200).save(self.image)
        with fitz.open() as document:
            first = document.new_page()
            first.insert_text((40, 100), "Native text", fontsize=16)
            second = document.new_page()
            second.insert_text((40, 50), "Heading", fontsize=14)
            second.insert_image(fitz.Rect(30, 75, 430, 255), filename=self.image)
            document.save(self.document)

    def test_native_coverage_distinguishes_mixed_page(self):
        pages = reader.read(self.document, [], "")["pages"]
        self.assertIn("Native text", pages[1]["text"])
        self.assertIn("Heading", pages[2]["text"])
        self.assertNotIn("Mari", pages[2]["text"])
        self.assertEqual("ok", pages[1]["status"])
        self.assertEqual("needs_ocr", pages[2]["status"])

    def test_selected_ocr_has_word_coordinates_and_confidence(self):
        result = reader.read(self.document, [2], "est+eng")
        self.assertEqual(2, result["count"])
        self.assertEqual([2], list(result["pages"]))
        page = result["pages"][2]
        self.assertIn("Mari Maasikas", page["text"])
        word = next(w for w in page["words"] if w["text"] == "Mari")
        self.assertGreater(word["confidence"], 0)
        self.assertTrue(fitz.Rect(30, 75, 430, 255).contains(fitz.Rect(word["bbox"])))

    def test_single_image_and_out_of_bounds(self):
        self.assertIn("Mari", reader.read(self.image, [], "est+eng")["pages"][1]["text"])
        with self.assertRaises(ValueError):
            reader.read(self.document, [3], "")


if __name__ == "__main__":
    unittest.main()
