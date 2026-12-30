/** Static-only SVG allowlist. Scripts, events, foreign content, animation and external references are removed. */
import sanitizeHtml from 'sanitize-html';
import { stripProlog } from '../intake/sniff.ts';

const TAGS = ['svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'textPath', 'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask', 'pattern', 'marker', 'filter', 'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite', 'feConvolveMatrix', 'feDiffuseLighting', 'feDisplacementMap', 'feDistantLight', 'feDropShadow', 'feFlood', 'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR', 'feGaussianBlur', 'feMerge', 'feMergeNode', 'feMorphology', 'feOffset', 'fePointLight', 'feSpecularLighting', 'feSpotLight', 'feTile', 'feTurbulence', 'view', 'style'];
const ATTRS = ['id', 'class', 'style', 'xmlns', 'xmlns:xlink', 'viewBox', 'version', 'width', 'height', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'fr', 'd', 'points', 'transform', 'preserveAspectRatio', 'role', 'aria-label', 'aria-labelledby', 'aria-hidden', 'focusable', 'href', 'xlink:href', 'offset', 'gradientUnits', 'gradientTransform', 'spreadMethod', 'patternUnits', 'patternContentUnits', 'patternTransform', 'clipPathUnits', 'maskUnits', 'maskContentUnits', 'mask-type', 'markerWidth', 'markerHeight', 'markerUnits', 'orient', 'refX', 'refY', 'filterUnits', 'primitiveUnits', 'in', 'in2', 'result', 'mode', 'type', 'values', 'stdDeviation', 'dx', 'dy', 'k1', 'k2', 'k3', 'k4', 'operator', 'radius', 'scale', 'seed', 'baseFrequency', 'numOctaves', 'stitchTiles', 'tableValues', 'slope', 'intercept', 'amplitude', 'exponent', 'edgeMode', 'xChannelSelector', 'yChannelSelector', 'surfaceScale', 'diffuseConstant', 'specularConstant', 'specularExponent', 'lighting-color', 'azimuth', 'elevation', 'z', 'pathLength', 'textLength', 'lengthAdjust', 'startOffset', 'rotate',
  'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity', 'color', 'stop-color', 'stop-opacity', 'clip-path', 'clip-rule', 'mask', 'filter', 'flood-color', 'flood-opacity', 'marker-start', 'marker-mid', 'marker-end', 'font-family', 'font-size', 'font-weight', 'font-style', 'text-anchor', 'dominant-baseline', 'alignment-baseline', 'letter-spacing', 'visibility', 'display', 'overflow', 'vector-effect', 'shape-rendering', 'paint-order', 'color-interpolation-filters', 'mix-blend-mode', 'isolation'];
const LOCAL_REF = /^#[\w.:-]+$/;
const badCss = (v: string): boolean => /url\((?!\s*["']?#)|expression|javascript:|@import|behavior\s*:|-moz-binding/i.test(v);

/** Written as a scan, because a pattern gets very slow on a damaged file. */
function dropInstructions(s: string): string {
  let out = ''; let i = 0;
  for (;;) { const a = s.indexOf('<?', i); if (a < 0) return out + s.slice(i); out += s.slice(i, a); const b = s.indexOf('?>', a); if (b < 0) return out; i = b + 2; }
}

export function sanitizeSvg(input: string): { svg: string; removed: boolean } {
  const src = dropInstructions(stripProlog(input) ?? '');
  const svg = sanitizeHtml(src, {
    allowedTags: TAGS, allowedAttributes: { '*': ATTRS }, allowVulnerableTags: true, allowedSchemes: [], allowProtocolRelative: false, parseStyleAttributes: false,
    parser: { lowerCaseTags: false, lowerCaseAttributeNames: false, xmlMode: true },
    transformTags: { '*': (tagName, attribs) => ({ tagName, attribs: Object.fromEntries(Object.entries(attribs).filter(([k, v]) => !((k === 'href' || k === 'xlink:href') && !LOCAL_REF.test(v)) && !(typeof v === 'string' && badCss(v)))) }) },
    exclusiveFilter: (f) => f.tag === 'style' && badCss(f.text),
  }).trim();
  const removed = /<(script|foreignObject|animate|set|iframe|image|a)\b|\son\w+\s*=|javascript:/i.test(src);
  return { svg: /\sxmlns=/.test(svg.slice(0, 400)) ? svg : svg.replace(/^<svg/, '<svg xmlns="http://www.w3.org/2000/svg"'), removed };
}

export function svgSize(svg: string): { width: number; height: number } {
  const head = /<svg[^>]*>/.exec(svg)?.[0] ?? '';
  const n = (a: string): number => parseFloat(new RegExp(`\\s${a}="([\\d.]+)(?:px)?"`).exec(head)?.[1] ?? '');
  const vb = /viewBox="([^"]+)"/.exec(head)?.[1]?.trim().split(/[\s,]+/).map(Number);
  return { width: Math.round(n('width') || vb?.[2] || 100), height: Math.round(n('height') || vb?.[3] || 100) };
}
