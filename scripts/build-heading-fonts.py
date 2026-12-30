"""Build the two heading faces a website can pair with Inter: public/fonts/heading-bvp.woff2 (Be Vietnam
Pro) and public/fonts/heading-serif.woff2 (from Lora).

Both are under the SIL Open Font License (public/fonts/OFL-BeVietnamPro.txt, OFL-Lora.txt). "Lora" is a
Reserved Font Name, so the reduced file carries another name inside and in the stylesheet. The
stylesheets name the other face "Website Heading Sans", so a site's own `font` never picks it up. Latin
and Vietnamese only: asks for the same code points as inter-latin-vi, and one the source lacks falls to
the body font. Headings are bold, so one weight is enough.

Sources: BeVietnamPro-Bold.ttf and Lora[wght].ttf (saved as Lorawght.ttf) of github.com/google/fonts.
Needs fontTools 4.55 and brotli (see build-inter-latin-vi.py), then:
python3 scripts/build-heading-fonts.py <fontTools dir> <dir with the two .ttf> <output dir>
"""

import io
import re
import sys
from pathlib import Path

sys.path.insert(0, sys.argv[1])

from fontTools import subset  # noqa: E402
from fontTools.ttLib import TTFont  # noqa: E402
from fontTools.varLib import instancer  # noqa: E402

sources, out = Path(sys.argv[2]), Path(sys.argv[3])

# Keep in step with the unicode-range of the heading faces in resources/css/storefront.css and admin-website-look.css.
RANGES = (
    "U+0000-00FF, U+0102-0103, U+0110-0111, U+0128-0129, U+0131, U+0152-0153, U+0168-0169, "
    "U+01A0-01A1, U+01AF-01B0, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0300-0301, U+0303-0304, "
    "U+0308-0309, U+0323, U+0329, U+1EA0-1EF9, U+2000-206F, U+2074, U+20AB-20AC, U+2122, U+2191, "
    "U+2193, U+2212, U+2215, U+FEFF, U+FFFD"
)
points = [
    point
    for part in RANGES.split(",")
    for first, last in [re.match(r"U\+(\w+)(?:-(\w+))?", part.strip()).groups()]
    for point in range(int(first, 16), int(last or first, 16) + 1)
]


def build(source: str, target: str, name: str | None, wght: int | None) -> None:
    font = TTFont(sources / source)
    options = subset.Options()
    options.layout_features = [f for f in options.layout_features if f not in ("frac", "numr", "dnom")] + ["lnum"]
    options.hinting = False
    options.name_IDs = ["*"]
    options.name_languages = ["*"]
    options.notdef_outline = True
    subsetter = subset.Subsetter(options)
    subsetter.populate(unicodes=points)
    subsetter.subset(font)
    buffer = io.BytesIO()
    font.save(buffer)
    buffer.seek(0)
    font = TTFont(buffer)
    if wght is not None:
        font = instancer.instantiateVariableFont(font, {"wght": wght})
    if name is not None:
        # every name a person or a program sees; copyright, licence and designer lines stay
        for record in list(font["name"].names):
            if record.nameID in (1, 3, 4, 6, 16, 18, 25):
                font["name"].setName(name.replace(" ", "") if record.nameID == 6 else name, record.nameID, record.platformID, record.platEncID, record.langID)
    font.flavor = "woff2"
    font.save(out / target)
    head, os2 = font["head"], font["hhea"]
    width = sum(font["hmtx"][g][0] for c, g in font.getBestCmap().items() if 97 <= c <= 122) / 26 / head.unitsPerEm
    print(target, (out / target).stat().st_size, "bytes", font["name"].getDebugName(4), "ascent", os2.ascent / head.unitsPerEm, "descent", os2.descent / head.unitsPerEm, "gap", os2.lineGap, "a-z", round(width, 4), "missing", [hex(p) for p in points if p > 0x9F and p not in font.getBestCmap() and p < 0x1F00][:6])


build("BeVietnamPro-Bold.ttf", "heading-bvp.woff2", None, None)
build("Lorawght.ttf", "heading-serif.woff2", "Website Heading Serif", 700)
