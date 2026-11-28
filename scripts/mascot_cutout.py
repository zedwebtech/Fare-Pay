"""Cut the white background out of generated mascot JPEGs and save small transparent WebP/PNG files."""
import sys
from collections import deque
from PIL import Image, ImageFilter

def cutout(src, dst, size=320):
    im = Image.open(src).convert('RGBA')
    w, h = im.size
    px = im.load()
    seen = bytearray(w * h)
    q = deque()
    for x in range(w):
        q.append((x, 0)); q.append((x, h - 1))
    for y in range(h):
        q.append((0, y)); q.append((w - 1, y))
    def light(p):
        r, g, b, _ = p
        return r > 228 and g > 228 and b > 228 or (abs(r - g) < 14 and abs(g - b) < 14 and r > 200)
    while q:
        x, y = q.popleft()
        i = y * w + x
        if seen[i]:
            continue
        seen[i] = 1
        if not light(px[x, y]):
            continue
        px[x, y] = (255, 255, 255, 0)
        if x > 0: q.append((x - 1, y))
        if x < w - 1: q.append((x + 1, y))
        if y > 0: q.append((x, y - 1))
        if y < h - 1: q.append((x, y + 1))
    a = im.split()[3].filter(ImageFilter.MinFilter(3)).filter(ImageFilter.GaussianBlur(0.8))
    im.putalpha(a)
    box = im.getbbox()
    if box:
        im = im.crop(box)
    im.thumbnail((size, size), Image.LANCZOS)
    im.save(dst, 'WEBP', quality=88, method=6)

if __name__ == '__main__':
    for name in sys.argv[2:]:
        cutout(f'{sys.argv[1]}/{name}.jpg', f'/app/assets/mascots/{name}.webp')
        print('ok', name)
