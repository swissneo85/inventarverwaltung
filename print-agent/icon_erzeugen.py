"""Erzeugt druck-agent.ico für den Build (gleiches Bild wie das Tray-Symbol im Zustand «bereit»)."""

import sys
from pathlib import Path

from PIL import Image, ImageDraw

sys.path.insert(0, str(Path(__file__).resolve().parent))
FARBE = (16, 185, 129)


def symbol(s: int) -> Image.Image:
    # Kopie von tray.symbol, ohne pystray zu laden
    bild = Image.new("RGBA", (s, s), (0, 0, 0, 0))
    d = ImageDraw.Draw(bild)
    d.ellipse((0, 0, s - 1, s - 1), fill=FARBE)
    d.rounded_rectangle((s * 0.18, s * 0.30, s * 0.82, s * 0.70), radius=s * 0.06, fill="white")
    m = s * 0.09
    for x, y in ((0.24, 0.36), (0.24, 0.52), (0.40, 0.36)):
        d.rectangle((s * x, s * y, s * x + m, s * y + m), fill=(31, 41, 55))
    for y in (0.40, 0.52):
        d.rectangle((s * 0.55, s * y, s * 0.76, s * y + s * 0.05), fill=(31, 41, 55))
    return bild


if __name__ == "__main__":
    ziel = Path(sys.argv[1] if len(sys.argv) > 1 else "druck-agent.ico")
    symbol(256).save(ziel, sizes=[(16, 16), (24, 24), (32, 32), (48, 48), (64, 64), (256, 256)])
    print(f"{ziel} geschrieben")
