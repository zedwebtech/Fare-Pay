#!/usr/bin/env python3
"""Zip a folder with zopfli deflate (standard ZIP/deflate - opens everywhere, ~5% smaller than zip -9).
Usage: zip_zopfli.py <src_dir> <out.zip>   Falls back to zlib level 9 when zopfli is not installed."""
import os, sys, zipfile, zlib

try:
    import zopfli.zlib as zz

    class _ZopfliDeflate:
        def __init__(self): self.buf = []
        def compress(self, data): self.buf.append(data); return b''
        def flush(self):
            raw = zz.compress(b''.join(self.buf), numiterations=8)
            return raw[2:-4]  # zlib stream -> raw deflate (drop header + adler32)

    _orig = zipfile._get_compressor
    zipfile._get_compressor = lambda ct, lvl=None: _ZopfliDeflate() if ct == zipfile.ZIP_DEFLATED else _orig(ct, lvl)
except ImportError:
    pass

src, out = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as z:
    for root, dirs, files in os.walk(src):
        dirs.sort()
        if root != src:
            z.write(root, os.path.relpath(root, src) + '/')  # directory entry (keeps empty folders, like zip -r)
        for f in sorted(files):
            if f == '.DS_Store': continue
            p = os.path.join(root, f)
            z.write(p, os.path.relpath(p, src))
# Self-check: every entry must decompress with plain zlib (what servers / unzip use).
with zipfile.ZipFile(out) as z:
    bad = z.testzip()
    if bad: sys.exit('corrupt entry: ' + bad)
