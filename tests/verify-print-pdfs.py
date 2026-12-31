import json
from pathlib import Path

import pymupdf as fitz

output = Path(__file__).resolve().parents[1] / "storage" / "qa" / "print"
fixture = json.loads((output / "fixture.json").read_text(encoding="utf-8"))
expected_slips = {
    "single-slip": ["first"],
    "all-slips": ["first", "second"],
    "department-slips": ["first"],
    "all-department-slips": ["first", "second"],
    "reference-slip": ["reference"],
    "paginated-slips": fixture["batch"],
}
results = []


def verify_receipt(page, person, filename, index):
    flat = " ".join(page.get_text().split())
    assert flat.count("SLIP GAJI Yayasan Mutiara Hikmah") == 1, (filename, index)
    assert "Nomor slip" in flat, (filename, index)
    logos = sorted((fitz.Rect(box) for kind, box in page.get_bboxlog() if kind == "fill-image"), key=lambda rect: rect.width)
    assert len(logos) == 2 and logos[0].y1 < page.rect.height / 8, (filename, index, "header logo")
    watermark = logos[1]
    assert abs(watermark.width * 25.4 / 72 - 72) < 1, (filename, index, "watermark width")
    assert abs((watermark.x0 + watermark.x1 - page.rect.width) / 2) < 3, (filename, index, "horizontal center")
    assert abs((watermark.y0 + watermark.y1 - page.rect.height) / 2) < 3, (filename, index, "vertical center")
    assert person["name"] in flat and person["nip"] in flat, (filename, index, "identity")
    assert f"SG-{person['id']}" in flat, (filename, index, "reference")
    for field, value in person["numbers"].items():
        formatted = f"{int(value):,}".replace(",", ".")
        expected = "-Rp " + formatted[1:] if formatted.startswith("-") else formatted
        assert expected in flat or str(value) in flat, (filename, index, field, expected)
    for label in ("GAJI BERSIH", "PENGHASILAN", "POTONGAN", "Penghasilan bruto", "Total potongan", "Hari efektif", "Jumlah overtime", "Penerima", "Tambun"):
        assert label in flat, (filename, index, label)
    for excluded in ("Filter laporan", "Cetak / Simpan PDF", "Ruang kerja", "Pratinjau", "Rincian gaji"):
        assert excluded not in flat, (filename, index, excluded)
    net = page.search_for("Gaji bersih")[0]
    identity = page.search_for("NIP")[0]
    assert net.y0 < identity.y0, (filename, index, "net above identity")
    last_total = page.search_for("Total potongan")[0].y1
    income = next(location for location in page.search_for("Penghasilan") if location.y0 > last_total)
    deductions = next(location for location in page.search_for("Potongan") if location.y0 > last_total)
    assert abs(income.y0 - deductions.y0) < 2 and income.x1 < deductions.x0, (filename, index, "columns")


for filename in sorted(output.glob("*.pdf")):
    with fitz.open(filename) as document:
        people = expected_slips.get(filename.stem)
        expected_size = (210, 297) if people else (297, 210)
        if people:
            assert len(document) == len(people), (filename.name, len(document))
        if filename.stem in ("rekap_periode", "rekap_periode_bagian", "detailed"):
            assert len(document) > 1, filename.name
        for index, page in enumerate(document):
            width, height = page.rect.width * 25.4 / 72, page.rect.height * 25.4 / 72
            assert abs(width - expected_size[0]) < 0.5 and abs(height - expected_size[1]) < 0.5, (filename.name, width, height)
            text = page.get_text()
            assert "YAYASAN MUTIARA HIKMAH" in text.upper(), (filename.name, "missing title", index + 1)
            assert fixture["officer"] in text, (filename.name, "missing officer", index + 1)
            assert "31-Oct-2026, 16:30:25 WIB" in text, (filename.name, "missing print time", index + 1)
            if people:
                person = people[index]
                verify_receipt(page, fixture[person] if isinstance(person, str) else person, filename.name, index + 1)
            else:
                lines = {line.strip() for line in text.splitlines()}
                salary_groups = {"PENGHASILAN", "POTONGAN", "GAJI BERSIH"}
                if filename.stem == "gapok":
                    expected_groups = {"PENGHASILAN", "TARIF", "TOTAL TETAP"}
                elif filename.stem == "absensi":
                    expected_groups = {"KEHADIRAN"}
                elif filename.stem == "detailed":
                    expected_groups = next(
                        groups for suffix, groups in {
                            " - PENGHASILAN": {"PENGHASILAN"},
                            " - POTONGAN": {"POTONGAN"},
                            " - KEHADIRAN DAN JUMLAH KEGIATAN": {"KEHADIRAN"},
                            " - RINGKASAN PENGHASILAN": salary_groups,
                        }.items() if any(line.endswith(suffix) for line in lines)
                    )
                else:
                    expected_groups = salary_groups
                heading_end = page.search_for("Dicetak oleh")[0].y1
                group_text = " ".join(page.get_text(clip=fitz.Rect(0, heading_end, page.rect.width, heading_end + 60)).split())
                missing = {label for label in expected_groups if label not in group_text}
                assert not missing, (filename.name, index + 1, missing)
            margin = 12 * 72 / 25.4 - 2
            for x0, y0, x1, y1, word, *_ in page.get_text("words"):
                assert x0 >= margin and y0 >= margin, (filename.name, "outside top/left", index + 1, word)
                assert x1 <= page.rect.width - margin and y1 <= page.rect.height - margin, (filename.name, "outside bottom/right", index + 1, word)
            if index == 0 or index == len(document) - 1:
                page.get_pixmap(matrix=fitz.Matrix(1.5, 1.5), alpha=False).save(output / f"{filename.stem}-page-{index + 1}.png")
        results.append({"file": filename.name, "pages": len(document), "paper_mm": expected_size})

(output / "verification.json").write_text(json.dumps(results, indent=2), encoding="utf-8")
print(json.dumps(results, indent=2))
print("PASS: A4 portrait slips and landscape recaps; identities, totals, margins, and pagination.")
