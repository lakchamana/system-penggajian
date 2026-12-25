"""Verify PDF content, page boundaries, and layout from the employee portal."""
import json
from pathlib import Path

import pymupdf as fitz

root = Path(__file__).resolve().parents[1] / "storage/qa/employee-portal"
expected = json.loads((root / "slip-expected.json").read_text(encoding="utf-8"))
documents = {
    "admin-reference-slip.pdf": ["3.000.000"],
    "employee-slip-a4.pdf": ["3.000.000"],
    "employee-slip-a4-long.pdf": [None],
    "employee-slip-download.pdf": ["3.000.000"],
    "employee-slip-download-long.pdf": [None],
    "employee-slip-download-signed.pdf": ["Admin QA Kedua"],
    "employee-slip-download-batch.pdf": ["100.000", "200.000"],
}


def verify_receipt(page, filename):
    assert abs(page.rect.width - 595.28) < 3 and abs(page.rect.height - 841.89) < 3, page.rect
    text = page.get_text()
    flat = " ".join(text.split())
    for label in (
        "SLIP GAJI Yayasan Mutiara Hikmah", "DUMMY001", "Accounting", "Penerima",
        "Gaji bersih", "Penghasilan", "Potongan", "Hari efektif", "Nomor slip",
        "Kehadiran dan kegiatan", "Tambun", "WIB",
    ):
        assert label in flat, (filename, label)
    assert flat.count("SLIP GAJI Yayasan Mutiara Hikmah") == 1, filename
    logos = sorted((fitz.Rect(box) for kind, box in page.get_bboxlog() if kind == "fill-image"), key=lambda rect: rect.width)
    assert len(logos) == 2 and logos[0].y1 < page.rect.height / 8, (filename, "header logo")
    watermark = logos[1]
    assert abs(watermark.width * 25.4 / 72 - 72) < 1, (filename, "watermark width")
    assert abs((watermark.x0 + watermark.x1 - page.rect.width) / 2) < 3, (filename, "horizontal center")
    assert abs((watermark.y0 + watermark.y1 - page.rect.height) / 2) < 3, (filename, "vertical center")
    assert page.search_for("Gaji bersih")[0].y0 < page.search_for("NIP")[0].y0, filename
    for excluded in ("Ubah Password Awal", "Ruang kerja", "Rincian gaji", "Bagikan", "Unduh PDF"):
        assert excluded not in text, (filename, excluded)
    for x0, y0, x1, y1, word, *_ in page.get_text("words"):
        assert x0 >= 32 and x1 <= page.rect.width - 32, (filename, word, x0, x1)
        assert y0 >= 32 and y1 <= page.rect.height - 32, (filename, word, y0, y1)
    return flat


for filename, page_values in documents.items():
    with fitz.open(root / filename) as document:
        assert len(document) == len(page_values), (filename, len(document))
        for index, (page, value) in enumerate(zip(document, page_values), start=1):
            flat = verify_receipt(page, filename)
            if value is None:
                assert expected["name"] in flat, filename
                assert expected["department"] in flat, filename
                for number in expected["numbers"].values():
                    formatted = f"{int(number):,}".replace(",", ".")
                    assert formatted in flat or str(number) in flat, (filename, formatted)
            else:
                assert value in flat, (filename, value)
            if len(page_values) > 1:
                assert page_values[1 if index == 1 else 0] not in flat, (filename, index)
            page.get_pixmap(matrix=fitz.Matrix(1.25, 1.25), alpha=False).save(
                root / f"{Path(filename).stem}-page-{index}.png"
            )
        print(f"PASS: {filename}; {len(document)} A4 portrait page(s), complete contents and margins.")
