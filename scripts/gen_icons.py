#!/usr/bin/env python3
"""Generate crisp FARE PAY 'P' icons (no AI, guaranteed letter)."""
from PIL import Image, ImageDraw, ImageFont

FONT = "/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf"
OUT = "/app/assets"
TOP = (99, 102, 241)     # indigo-500
BOT = (67, 56, 202)      # indigo-700
WHITE = (255, 255, 255, 255)


def rounded_mask(size, radius):
    m = Image.new("L", (size, size), 0)
    d = ImageDraw.Draw(m)
    d.rounded_rectangle([0, 0, size - 1, size - 1], radius=radius, fill=255)
    return m


def gradient(size):
    g = Image.new("RGB", (size, size), TOP)
    px = g.load()
    for y in range(size):
        t = y / (size - 1)
        r = int(TOP[0] + (BOT[0] - TOP[0]) * t)
        gr = int(TOP[1] + (BOT[1] - TOP[1]) * t)
        b = int(TOP[2] + (BOT[2] - TOP[2]) * t)
        for x in range(size):
            px[x, y] = (r, gr, b)
    return g


def make(size, radius_ratio=0.22, font_ratio=0.62):
    # supersample 4x for smooth edges
    ss = 4
    S = size * ss
    base = gradient(S)
    mask = rounded_mask(S, int(S * radius_ratio))
    img = Image.new("RGBA", (S, S), (0, 0, 0, 0))
    img.paste(base, (0, 0), mask)

    draw = ImageDraw.Draw(img)
    fnt = ImageFont.truetype(FONT, int(S * font_ratio))
    bbox = draw.textbbox((0, 0), "P", font=fnt)
    w = bbox[2] - bbox[0]
    h = bbox[3] - bbox[1]
    x = (S - w) / 2 - bbox[0]
    y = (S - h) / 2 - bbox[1]
    draw.text((x, y), "P", font=fnt, fill=WHITE)

    return img.resize((size, size), Image.LANCZOS)


def main():
    make(512).save(f"{OUT}/farepay-icon.png")
    make(192).save(f"{OUT}/farepay-icon-192.png")
    make(180).save(f"{OUT}/apple-touch-icon.png")
    make(32, radius_ratio=0.25, font_ratio=0.70).save(f"{OUT}/favicon-32.png")
    print("done")


if __name__ == "__main__":
    main()
