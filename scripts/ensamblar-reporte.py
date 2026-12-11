"""Une la portada institucional al PDF del cuerpo generado con reporte.mjs."""

import argparse
from pathlib import Path

from pypdf import PageObject, PdfReader, PdfWriter, Transformation
from pypdf.constants import PageLabelStyle


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("cuerpo", type=Path, help="PDF impreso desde el HTML del reporte")
    parser.add_argument("salida", type=Path, help="PDF final con portada")
    args = parser.parse_args()

    repo = Path(__file__).resolve().parent.parent
    cover = PdfReader(repo / "docs/portada/reporte.pdf").pages[0]
    body = PdfReader(args.cuerpo)
    width, height = map(float, (body.pages[0].mediabox.width, body.pages[0].mediabox.height))
    cover_width, cover_height = map(float, (cover.mediabox.width, cover.mediabox.height))
    scale = min(width / cover_width, height / cover_height)
    transform = Transformation().scale(scale).translate(
        (width - cover_width * scale) / 2, (height - cover_height * scale) / 2
    )
    cover_page = PageObject.create_blank_page(width=width, height=height)
    cover_page.merge_transformed_page(cover, transform)

    report = PdfWriter()
    report.add_page(cover_page)
    report.append(body)
    report.set_page_label(0, 0, prefix="Portada")
    report.set_page_label(1, len(report.pages) - 1, style=PageLabelStyle.DECIMAL, start=1)
    report.add_metadata({"/Title": "SchoolHub · Reporte final", "/Author": "Equipo 9"})
    report.write(args.salida)


if __name__ == "__main__":
    main()
