# Bundled third-party code

The bundled notice identifies qrcode-generator 1.4.4 by Kazuhiko Arase, copyright 2009, MIT. See [the retained permission notice](public/assets/QR-LICENSE.txt) and [the bundled script](public/assets/qrcode.js). Both are included in source and shared distributions.

The bundled script matches `package/qrcode.js` in the [npm release archive](https://registry.npmjs.org/qrcode-generator/-/qrcode-generator-1.4.4.tgz) byte for byte. The archive was checked against the [registry SHA-512 integrity value](https://registry.npmjs.org/qrcode-generator/1.4.4).

Script SHA-256: `18ae399f81182bc9de916e9c77b195df20cc58d6f2d55a62b085a299f1bf1780`.

## Manrope

The administration workspace uses a local WOFF2 copy of Manrope from the existing WAPM assets. The embedded metadata identifies version 4.505 and states Copyright 2019 The Manrope Project Authors. The accompanying Google Fonts license text carries the 2018 notice. See [SIL OFL 1.1](public/assets/OFL-Manrope.txt) and [upstream](https://github.com/google/fonts/tree/main/ofl/manrope).

### Reproducing the bundled WOFF2

Download [Manrope variable TTF](https://raw.githubusercontent.com/google/fonts/main/ofl/manrope/Manrope%5Bwght%5D.ttf) as `Manrope[wght].ttf`. The upstream branch can change. Use the exact input digest below. The bundled OFL text differs from the checked Google Fonts copy only by trailing whitespace.

Run with fontTools 4.61.1 and Brotli 1.2.1. The timestamp is the OpenType modification time stored in the distributed WOFF2.

```python
from hashlib import sha256
from pathlib import Path
from fontTools.ttLib import TTFont

src = Path("Manrope[wght].ttf")
if sha256(src.read_bytes()).hexdigest() != "3ae11c49db0455a3cc33e37d380f20fdb8c7f8b41dc07625c177e3d87a9d6ae6":
    raise ValueError("Unexpected TTF input")
font = TTFont(src, recalcTimestamp=False)
font["head"].modified = 3875161027
font.flavor = "woff2"
out = Path("reproduced.woff2")
font.save(out)
if sha256(out.read_bytes()).hexdigest() != "27220a9a80c9bdd901ea57a3f72f0eb9741be88fbfaaf0af3d54cef4a7eaefdb":
    raise ValueError("Unexpected WOFF2 output")
```

## 中文核验摘要

二维码脚本与 npm 发行包内的同名脚本逐字节一致。使用上方指定的 Google Fonts 原始字体、工具版本和时间戳可重建完全相同的 WOFF2。核验范围为上述两项资源。
