/** Block template specs for the generated theme. */
import type { BlockSpec } from '../../contracts/types.ts';

type A = Record<string, unknown>;
const b = (name: string, attributes: A = {}, innerBlocks: BlockSpec[] = []): BlockSpec => ({ name: name.includes('/') ? name : `core/${name}`, attributes, innerBlocks });
const flow = { layout: { type: 'default' } };
const measure = { layout: { type: 'constrained' } };
const named = (name: string): A => ({ metadata: { name } });
const part = (slug: string, tagName = 'div'): BlockSpec => b('template-part', { slug, tagName });

export interface TemplateInput { hasHeader: boolean; hasFooter: boolean; mainClass: string; regions: boolean; text: (s: string) => string }

/** Since WordPress 6.9 the date comes from a binding, and unbound markup is migrated on open. */
const DATE = b('post-date', { metadata: { bindings: { datetime: { source: 'core/post-data', args: { field: 'date' } } } } });
const PADDED: A = { style: { spacing: { padding: { top: '3rem', bottom: '3rem', left: '1.5rem', right: '1.5rem' } } } };
const PAD: A = { style: { spacing: { padding: { top: '4rem', bottom: '4rem', left: '1.5rem', right: '1.5rem' } } } };

export function buildTemplates(o: TemplateInput): { templates: Record<string, BlockSpec[]>; parts: Record<string, BlockSpec[]>; custom: { name: string; title: string; postTypes: string[] }[] } {
  // The region block shows the same template part, and also widgets and per-page overrides. A plain part is the fallback.
  const region = (slug: string, tagName = 'div'): BlockSpec => (o.regions ? b('liteforge/region', { region: slug }) : part(slug, tagName));
  const top = [region('header-utility'), ...(o.hasHeader ? [part('header', 'header')] : [b('group', { tagName: 'header', className: 'lf-default-header', ...measure, ...PAD }, [b('site-title')])])];
  const widgets = b('group', { className: 'lf-collapse', ...named('Footer columns'), layout: { type: 'constrained', contentSize: 'var(--wp--style--global--wide-size)' } }, o.regions
    ? [b('group', { className: 'lfst-footer-columns', ...PADDED, ...flow }, [1, 2, 3, 4].map((i) => region(`footer-${i}`)))]
    : [b('columns', PADDED, [1, 2, 3, 4].map((i) => b('column', {}, [part(`footer-${i}`)])))]);
  const bottom = [widgets, ...(o.hasFooter ? [part('footer', 'footer')] : [])];
  const frame = (inner: BlockSpec[], main: A = {}): BlockSpec[] => [...top, b('group', { tagName: 'main', ...(o.mainClass ? { className: o.mainClass } : {}), ...named('Main'), ...flow, ...main }, [region('content-before'), ...inner, region('content-after')]), ...bottom];
  const canvas = frame([b('post-content', flow)]);
  const meta = b('group', { layout: { type: 'flex', flexWrap: 'wrap' }, style: { spacing: { blockGap: '0.75rem' } }, fontSize: 'hero-note', className: 'lf-meta' }, [DATE, b('post-author-name', { isLink: true }), b('post-terms', { term: 'category' })]);
  delete meta.attributes.fontSize;
  const comments = b('comments', { className: 'lf-comments' }, [b('comments-title'), b('comment-template', {}, [b('group', { ...flow, style: { spacing: { margin: { top: '1.5rem' } } } }, [b('comment-author-name'), b('comment-date'), b('comment-content'), b('comment-reply-link')])]), b('comments-pagination', {}, [b('comments-pagination-previous'), b('comments-pagination-numbers'), b('comments-pagination-next')]), b('post-comments-form')]);
  const postBody = [b('post-title', { level: 1 }), meta, b('post-featured-image', {}), b('post-content', measure), b('group', { tagName: 'nav', ariaLabel: o.text('Posts'), layout: { type: 'flex', justifyContent: 'space-between' }, style: { spacing: { margin: { top: '3rem' } } } }, [b('post-navigation-link', { type: 'previous', showTitle: true }), b('post-navigation-link', { type: 'next', showTitle: true })]), comments];
  const list = (query: A): BlockSpec => b('query', { queryId: 1, query: { perPage: 10, pages: 0, offset: 0, postType: 'post', order: 'desc', orderBy: 'date', author: '', search: '', exclude: [], sticky: '', ...query }, ...flow }, [
    b('post-template', { style: { spacing: { blockGap: '2.5rem' } } }, [b('post-featured-image', { isLink: true }), b('post-title', { isLink: true, level: 2 }), DATE, b('post-excerpt', { moreText: '' })]),
    b('query-pagination', { layout: { type: 'flex', justifyContent: 'space-between' }, style: { spacing: { margin: { top: '3rem' } } } }, [b('query-pagination-previous'), b('query-pagination-numbers'), b('query-pagination-next')]),
    b('query-no-results', {}, [b('paragraph', { content: o.text('Nothing here yet.') }), b('search', { label: o.text('Search'), buttonText: o.text('Search') })]),
  ]);
  const wrap = (inner: BlockSpec[]): BlockSpec => b('group', { ...measure, ...PAD, ...named('Content') }, inner);
  const sidebar = (side: 'left' | 'right'): BlockSpec[] => {
    const content = b('column', { width: '68%' }, [b('post-title', { level: 1 }), b('post-content', flow)]);
    const aside = b('column', { width: '32%', className: 'lf-sidebar' }, [region('sidebar-primary', 'aside'), region('sidebar-secondary', 'aside')]);
    return frame([b('group', { layout: { type: 'constrained', contentSize: 'var(--wp--style--global--wide-size)' }, ...PAD }, [b('columns', { style: { spacing: { blockGap: { left: '3rem' } } } }, side === 'left' ? [aside, content] : [content, aside])])]);
  };
  return {
    templates: {
      'front-page': canvas,
      'page-full-width': canvas,
      'page-landing': [b('group', { tagName: 'main', ...named('Main'), ...flow }, [b('post-content', flow)])],
      'page-left-sidebar': sidebar('left'),
      'page-right-sidebar': sidebar('right'),
      page: frame([wrap([b('post-title', { level: 1 }), b('post-featured-image')]), b('post-content', { ...measure, style: { spacing: { padding: { bottom: '4rem', left: '1.5rem', right: '1.5rem' } } } })]),
      single: frame([wrap(postBody)]),
      home: frame([wrap([b('heading', { level: 1, content: o.text('Latest posts') }), list({ inherit: true })])]),
      index: frame([wrap([b('query-title', { type: 'archive' }), list({ inherit: true })])]),
      archive: frame([wrap([b('query-title', { type: 'archive' }), b('term-description'), list({ inherit: true })])]),
      search: frame([wrap([b('query-title', { type: 'search' }), b('search', { label: o.text('Search'), buttonText: o.text('Search') }), list({ inherit: true })])]),
      '404': frame([wrap([b('heading', { level: 1, content: o.text('Page not found') }), b('paragraph', { content: o.text('The page may have moved. Try a search or go back to the homepage.') }), b('search', { label: o.text('Search'), buttonText: o.text('Search') }), b('buttons', {}, [b('button', { text: o.text('Go to the homepage'), url: 'https://liteforge.invalid/page/home' })])])]),
    },
    parts: {
      'sidebar-primary': [b('search', { label: o.text('Search'), buttonText: o.text('Search') }), b('heading', { level: 2, content: o.text('Recent posts'), fontSize: 'heading-3' }), b('latest-posts', { postsToShow: 5 }), b('heading', { level: 2, content: o.text('Categories'), fontSize: 'heading-3' }), b('categories')],
      ...Object.fromEntries(['sidebar-secondary', 'header-utility', 'content-before', 'content-after', 'footer-1', 'footer-2', 'footer-3', 'footer-4'].map((s) => [s, []])),
    },
    custom: [
      { name: 'page-full-width', title: 'Full width, no title', postTypes: ['page', 'post'] }, { name: 'page-landing', title: 'Landing page, no header or footer', postTypes: ['page'] },
      { name: 'page-left-sidebar', title: 'Left sidebar', postTypes: ['page', 'post'] }, { name: 'page-right-sidebar', title: 'Right sidebar', postTypes: ['page', 'post'] },
    ],
  };
}

export const PART_INFO: Record<string, { title: string; area: string; help: string }> = {
  header: { title: 'Header', area: 'header', help: 'Logo, site name and main menu.' }, footer: { title: 'Footer', area: 'footer', help: 'Bottom of every page.' },
  'header-utility': { title: 'Header utility bar', area: 'uncategorized', help: 'A thin strip above the header. Hidden while empty.' },
  'sidebar-primary': { title: 'Primary sidebar', area: 'uncategorized', help: 'Shown by the sidebar page templates.' }, 'sidebar-secondary': { title: 'Secondary sidebar', area: 'uncategorized', help: 'Below the primary sidebar. Hidden while empty.' },
  'content-before': { title: 'Before content', area: 'uncategorized', help: 'Above the content on every page. Hidden while empty.' }, 'content-after': { title: 'After content', area: 'uncategorized', help: 'Below the content on every page. Hidden while empty.' },
  'footer-1': { title: 'Footer column 1', area: 'uncategorized', help: 'Above the footer. Hidden while empty.' }, 'footer-2': { title: 'Footer column 2', area: 'uncategorized', help: 'Above the footer. Hidden while empty.' },
  'footer-3': { title: 'Footer column 3', area: 'uncategorized', help: 'Above the footer. Hidden while empty.' }, 'footer-4': { title: 'Footer column 4', area: 'uncategorized', help: 'Above the footer. Hidden while empty.' },
};
