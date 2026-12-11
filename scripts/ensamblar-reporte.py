"""Añade una portada de Word o combina el reporte final con sus anexos."""

import argparse
from pathlib import Path

from pypdf import PageObject, PdfReader, PdfWriter, Transformation
from pypdf.constants import PageLabelStyle


TITLES = {
    "reporte": "Reporte final",
    "anexos": "Anexos de evidencia",
    "propuesta": "Propuesta de proyecto",
}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("cuerpo", type=Path, help="PDF del cuerpo o reporte con portada")
    parser.add_argument("salida", type=Path, help="PDF final")
    options = parser.add_mutually_exclusive_group()
    options.add_argument("--portada", choices=TITLES, default="reporte")
    options.add_argument("--anexos", type=Path, help="PDF de anexos con su portada")
    args = parser.parse_args()

    body = PdfReader(args.cuerpo)
    if args.anexos:
        combined = PdfWriter()
        combined.append(body, outline_item="Reporte final")
        annex_start = len(combined.pages)
        combined.append(args.anexos, outline_item="Anexos de evidencia")
        combined.set_page_label(0, 0, prefix="Portada")
        combined.set_page_label(1, annex_start - 1, style=PageLabelStyle.DECIMAL, start=1)
        combined.set_page_label(annex_start, annex_start, prefix="Portada de anexos")
        combined.set_page_label(
            annex_start + 1, len(combined.pages) - 1,
            style=PageLabelStyle.DECIMAL, prefix="Anexos ", start=1,
        )
        combined.add_metadata({"/Title": "SchoolHub · Reporte final con anexos", "/Author": "Equipo 9"})
        combined.write(args.salida)
        return

    repo = Path(__file__).resolve().parent.parent
    cover = PdfReader(repo / "docs/portada" / (args.portada + ".pdf")).pages[0]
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
    report.add_metadata({"/Title": "SchoolHub · " + TITLES[args.portada], "/Author": "Equipo 9"})
    report.write(args.salida)


if __name__ == "__main__":
    main()
