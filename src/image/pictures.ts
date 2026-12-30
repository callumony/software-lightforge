/** Cuts the pictures out of a design and saves them as small WebP files. */
import { createHash } from 'node:crypto';
import fs from 'node:fs/promises';
import path from 'node:path';
import sharp from 'sharp';
import { LIMITS } from '../core/intake/limits.ts';
import { cornerRadius, type Box, type Raster, type Rgb } from './segment.ts';

export class Pictures {
  readonly files: string[] = []; private readonly seen = new Map<string, string>(); private readonly out: string;
  constructor(out: string) { this.out = out; }
  /** `ratio` is the number of picture pixels for each pixel of the design, so the cut keeps the full resolution. */
  async cut(source: string, ratio: number, prefix: string, r: Raster, box: Box, bg: Rgb): Promise<{ file: string; radius: number }> {
    const meta = await sharp(source).metadata(); const left = Math.min(meta.width - 1, box.x * ratio); const top = Math.min(meta.height - 1, box.y * ratio);
    const cut = await sharp(source, { limitInputPixels: LIMITS.pixels }).extract({ left, top, width: Math.min(box.w * ratio, meta.width - left), height: Math.min(box.h * ratio, meta.height - top) }).flatten({ background: '#fff' }).toColourspace('srgb').raw().toBuffer({ resolveWithObject: true });
    const round = cornerRadius(r, box, bg, null); const radius = round < 4 ? 0 : round; const key = createHash('sha256').update(`${cut.info.width}x`).update(cut.data).digest('hex'); const known = this.seen.get(key); if (known) return { file: known, radius };
    // Close to the original, because the conversion compresses every picture again for the theme.
    const image = sharp(cut.data, { raw: { width: cut.info.width, height: cut.info.height, channels: 3 } }); const [soft, exact] = await Promise.all([image.clone().webp({ quality: 95, effort: 6, smartSubsample: true }).toBuffer(), image.clone().webp({ lossless: true, effort: 6 }).toBuffer()]);
    const file = `images/${prefix}-${this.files.length + 1}.webp`; await fs.mkdir(path.join(this.out, 'images'), { recursive: true }); await fs.writeFile(path.join(this.out, file), exact.length <= soft.length * 1.4 ? exact : soft); this.files.push(file); this.seen.set(key, file); return { file, radius };
  }
}
