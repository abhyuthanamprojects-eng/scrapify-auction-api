"""Generate the password-reset illustration at 2x resolution."""
from pathlib import Path
from PIL import Image, ImageDraw, ImageFilter

S = 3
size = (240 * S, 150 * S)
canvas = Image.new("RGBA", size)

def box(coords):
    return tuple(int(v * S) for v in coords)

def gradient(bounds, top, bottom, radius):
    mask = Image.new("L", size)
    ImageDraw.Draw(mask).rounded_rectangle(box(bounds), radius * S, fill=255)
    layer = Image.new("RGBA", size)
    draw = ImageDraw.Draw(layer)
    for y in range(int(bounds[1] * S), int(bounds[3] * S) + 1):
        t = (y / S - bounds[1]) / (bounds[3] - bounds[1])
        color = tuple(round(a * (1-t) + b * t) for a, b in zip(top, bottom))
        draw.line((0, y, size[0], y), fill=(*color, 255))
    layer.putalpha(mask)
    canvas.alpha_composite(layer)

shadow = Image.new("RGBA", size)
ImageDraw.Draw(shadow).ellipse(box((65, 121, 184, 138)), fill=(0, 0, 0, 100))
canvas.alpha_composite(shadow.filter(ImageFilter.GaussianBlur(5 * S)))
draw = ImageDraw.Draw(canvas)
draw.rounded_rectangle(box((84, 17, 151, 94)), 33 * S, fill="#738ca8")
draw.rounded_rectangle(box((89, 20, 146, 91)), 28 * S, fill="#d9e5f4")
draw.rounded_rectangle(box((98, 29, 137, 84)), 19 * S, fill="#192c45")
gradient((71, 62, 163, 125), (255, 165, 65), (177, 53, 0), 17)
draw = ImageDraw.Draw(canvas)
draw.ellipse(box((109, 77, 125, 93)), fill="#672b14")
draw.polygon([box((114, 89)), box((120, 89)), box((123, 105)), box((111, 105))], fill="#672b14")
gradient((146, 97, 194, 106), (255, 224, 132), (213, 130, 25), 4)
draw = ImageDraw.Draw(canvas)
draw.rectangle(box((174, 103, 180, 113)), fill="#e6a334")
draw.ellipse(box((183, 88, 211, 116)), fill="#eeb64d")
draw.ellipse(box((189, 94, 205, 110)), fill="#192c45")
out = Path(__file__).with_name("password-lock.png")
canvas.resize((480, 300), Image.Resampling.LANCZOS).save(out)
