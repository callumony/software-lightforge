/** Hard limits applied to every import. */
export const LIMITS = {
  files: 5000,
  totalBytes: 512 * 1024 * 1024,
  fileBytes: 128 * 1024 * 1024,
  textBytes: 8 * 1024 * 1024,
  ratio: 120,
  pathLength: 220,
  depth: 16,
  pixels: 80_000_000,
  domNodes: 60_000,
  domDepth: 200,
  /** Pictures copied from other sites. */
  remoteFiles: 1000,
  remoteFileBytes: 25 * 1024 * 1024,
  remoteSvgBytes: 1024 * 1024,
  remoteTotalBytes: 300 * 1024 * 1024,
} as const;
