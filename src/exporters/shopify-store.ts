/** Store pages that the source design does not have. They are plain, work without scripts and use the design's own colors and fonts. */
import type { Prepared } from './common.ts';
import { byTag, classesOf } from '../core/model/dom.ts';

const json = (v: unknown): string => JSON.stringify(v, null, 2);
const template = (type: string): string => json({ sections: { main: { type, settings: {} } }, order: ['main'] });
const schema = (name: string, settings: unknown[] = []): string => `\n{% schema %}\n${json({ name, class: 'lf-store', settings })}\n{% endschema %}\n`;

export function storeCss(p: Prepared): string {
  // A button in the design lends its look to the store's buttons.
  const button = p.site.pages.flatMap((x) => [...byTag(x.body, 'a'), ...byTag(x.body, 'button')]).find((e) => classesOf(e).some((c) => /^(btn|button|cta)$/i.test(c)));
  const c = button ? p.site.cascade(p.site.pages[0]!, 1280) : null; const v = (k: string, d: string): string => (button && c!.get(button, k)) || d;
  return `.shopify-section{position:relative}.lf-plain{display:contents}.lf-anchor{position:absolute;inset-block-start:0}.lf-skip{position:absolute;inset-inline-start:1rem;top:-6rem;z-index:100;padding:.75rem 1rem;background:#fff;color:#111}.lf-skip:focus{top:1rem}main:focus{outline:0}
.lf-form-ok,.lf-form-errors{padding:1rem;border:1px solid currentColor;margin-block:0 1rem}.lf-form-errors ul{margin:0;padding-inline-start:1.25rem}
.lf-store{max-width:75rem;margin-inline:auto;padding:2.5rem 1.25rem;box-sizing:border-box}.lf-store *{box-sizing:border-box}.lf-store img{max-width:100%;height:auto;display:block}
.lf-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(15rem,100%),1fr));gap:2rem 1.25rem;padding:0;margin:1.5rem 0;list-style:none}.lf-grid a{color:inherit;text-decoration:none}.lf-grid a:hover{text-decoration:underline}.lf-grid img{aspect-ratio:1;object-fit:cover;width:100%;margin-block-end:.6rem}
.lf-two{display:grid;gap:2rem;grid-template-columns:repeat(auto-fit,minmax(min(20rem,100%),1fr));align-items:start}.lf-media{display:grid;gap:.75rem}.lf-price s{opacity:.7;margin-inline-start:.5rem}.lf-field{display:grid;gap:.35rem;margin-block:1rem;border:0;padding:0}
.lf-store :is(input:not([type=radio],[type=checkbox]),select,textarea){font:inherit;color:inherit;background:transparent;border:1px solid currentColor;padding:.6rem .75rem;min-height:2.75rem;max-width:100%}.lf-store input[type=number]{width:6rem}
.lf-button{font:inherit;cursor:pointer;display:inline-block;text-decoration:none;min-height:2.75rem;padding:${v('padding', '.7rem 1.4rem')};border:${v('border', '0')};border-radius:${v('border-radius', '0')};background:${v('background-color', v('background', '#1a1a1a'))};color:${v('color', '#fff')}}.lf-button[disabled]{opacity:.55;cursor:not-allowed}
.lf-store table{width:100%;border-collapse:collapse}.lf-store :is(td,th){padding:.75rem .5rem;border-block-end:1px solid;text-align:start;vertical-align:top}.lf-store td img{width:5rem}.lf-pages{display:flex;gap:1rem;justify-content:center;margin-block:2rem}.lf-hidden{position:absolute;clip-path:inset(50%);width:1px;height:1px;overflow:hidden}
@media (max-width:40rem){.lf-store table,.lf-store :is(tbody,tr,td){display:block}.lf-store thead{display:none}.lf-store td{border:0;padding:.25rem 0}.lf-store tr{border-block-end:1px solid;padding-block:1rem}}
`;
}

const CARD = `{% render 'product-card', product: product %}`;
const PAGES = `{% if paginate.pages > 1 %}<nav class="lf-pages" aria-label="{{ 'general.pages' | t }}">{% if paginate.previous %}<a href="{{ paginate.previous.url }}" rel="prev">{{ 'general.previous' | t }}</a>{% endif %}<span>{{ paginate.current_page }} / {{ paginate.pages }}</span>{% if paginate.next %}<a href="{{ paginate.next.url }}" rel="next">{{ 'general.next' | t }}</a>{% endif %}</nav>{% endif %}`;

export function storeTemplates(): Record<string, string> {
  return {
    'locales/en.default.json': json({
      accessibility: { skip_to_content: 'Skip to content' },
      general: { pages: 'Pages', previous: 'Previous', next: 'Next', search: 'Search', back_home: 'Back to the home page', not_found: 'Page not found', not_found_text: 'The address may be wrong, or the page may have moved.', empty: 'Nothing here yet.' },
      products: { add: 'Add to cart', sold_out: 'Sold out', quantity: 'Quantity', variant: 'Option', sale: 'Sale', regular: 'Regular price' },
      cart: { title: 'Your cart', empty: 'Your cart is empty.', product: 'Product', price: 'Price', quantity: 'Quantity', total: 'Total', remove: 'Remove', remove_item: 'Remove {{ title }}', update: 'Update cart', checkout: 'Check out', note: 'Order note', taxes: 'Taxes, discounts and shipping are calculated at checkout.', continue: 'Continue shopping' },
      search: { title: 'Search', results: { one: '{{ count }} result for “{{ terms }}”', other: '{{ count }} results for “{{ terms }}”' } },
      blog: { by: 'By {{ author }}', comments: 'Comments', name: 'Name', email: 'Email', message: 'Comment', post: 'Post comment', posted: 'Your comment was posted.', moderated: 'Your comment was sent and will appear once it is approved.' },
      password: { title: 'Opening soon', enter: 'Enter with a password', password: 'Password', submit: 'Enter' },
      gift_card: { title: 'Your gift card', code: 'Code', balance: 'Balance', expired: 'This gift card has expired.', shop: 'Start shopping' },
    }),
    'snippets/social-meta.liquid': `{%- liquid
  assign lf_image = page_image
  if lf_image == blank
    assign lf_image = settings.share_image
  endif
-%}
<meta property="og:site_name" content="{{ shop.name | escape }}">
<meta property="og:url" content="{{ canonical_url }}">
<meta property="og:title" content="{{ page_title | escape }}">
<meta property="og:type" content="{% if request.page_type == 'product' %}product{% elsif request.page_type == 'article' %}article{% else %}website{% endif %}">
<meta property="og:description" content="{{ page_description | default: shop.description | escape }}">
{% if lf_image != blank %}<meta property="og:image" content="https:{{ lf_image | image_url: width: 1200 }}">
<meta property="og:image:width" content="1200">
{% endif %}<meta name="twitter:card" content="summary_large_image">
`,
    'snippets/product-card.liquid': `{% comment %}Shows one product in a list. Pass the product as "product".{% endcomment %}
<li>
  <a href="{{ product.url }}">
    {% if product.featured_image %}{{ product.featured_image | image_url: width: 720 | image_tag: loading: 'lazy', sizes: '(min-width: 990px) 280px, 50vw', widths: '280, 400, 560, 720', alt: product.featured_image.alt }}{% endif %}
    <span>{{ product.title | escape }}</span>
  </a>
  {% render 'price', item: product %}
</li>
`,
    'snippets/price.liquid': `{% comment %}Shows the price of a product or variant passed as "item".{% endcomment %}
<p class="lf-price">{% if item.price_varies %}{{ item.price_min | money }} &ndash; {{ item.price_max | money }}{% else %}{{ item.price | money }}{% if item.compare_at_price > item.price %}<s><span class="lf-hidden">{{ 'products.regular' | t }}</span> {{ item.compare_at_price | money }}</s>{% endif %}{% endif %}{% unless item.available %} {{ 'products.sold_out' | t }}{% endunless %}</p>
`,
    'sections/main-product.liquid': `<div class="lf-two">
  <div class="lf-media">
    {% for media in product.media %}
      {% if media.media_type == 'image' %}{% if forloop.first %}{{ media | image_url: width: 1200 | image_tag: widths: '360, 540, 720, 1200', sizes: '(min-width: 990px) 560px, 100vw', fetchpriority: 'high' }}{% else %}{{ media | image_url: width: 1200 | image_tag: widths: '360, 540, 720, 1200', sizes: '(min-width: 990px) 560px, 100vw', loading: 'lazy' }}{% endif %}{% else %}{{ media | media_tag }}{% endif %}
    {% endfor %}
  </div>
  <div>
    <h1>{{ product.title | escape }}</h1>
    {% assign variant = product.selected_or_first_available_variant %}
    {% render 'price', item: variant %}
    {% form 'product', product %}
      {{ form.errors | default_errors }}
      {% if product.has_only_default_variant %}<input type="hidden" name="id" value="{{ variant.id }}">{% else %}
      <p class="lf-field"><label for="variant-{{ section.id }}">{{ 'products.variant' | t }}</label>
        <select id="variant-{{ section.id }}" name="id">{% for v in product.variants %}<option value="{{ v.id }}"{% if v == variant %} selected{% endif %}{% unless v.available %} disabled{% endunless %}>{{ v.title | escape }}, {{ v.price | money }}{% unless v.available %} ({{ 'products.sold_out' | t }}){% endunless %}</option>{% endfor %}</select></p>{% endif %}
      <p class="lf-field"><label for="quantity-{{ section.id }}">{{ 'products.quantity' | t }}</label><input id="quantity-{{ section.id }}" type="number" name="quantity" value="1" min="1"></p>
      <button class="lf-button" type="submit"{% unless product.available %} disabled{% endunless %}>{% if product.available %}{{ 'products.add' | t }}{% else %}{{ 'products.sold_out' | t }}{% endif %}</button>
      {{ form | payment_button }}
    {% endform %}
    <div>{{ product.description }}</div>
  </div>
</div>
<script type="application/ld+json">{{ product | structured_data }}</script>
${schema('Product')}`,
    'sections/main-collection.liquid': `<h1>{{ collection.title | escape }}</h1>
{% if collection.description != blank %}<div>{{ collection.description }}</div>{% endif %}
{% paginate collection.products by section.settings.per_page %}
  <ul class="lf-grid">{% for product in collection.products %}${CARD}{% else %}<li>{{ 'general.empty' | t }}</li>{% endfor %}</ul>
  ${PAGES}
{% endpaginate %}
${schema('Collection', [{ type: 'range', id: 'per_page', label: 'Products per page', min: 8, max: 48, step: 4, default: 24 }])}`,
    'sections/main-list-collections.liquid': `<h1>{{ page_title | escape }}</h1>
{% paginate collections by 24 %}
<ul class="lf-grid">{% for collection in collections %}<li><a href="{{ collection.url }}">{% if collection.featured_image %}{{ collection.featured_image | image_url: width: 720 | image_tag: loading: 'lazy', widths: '280, 400, 560, 720', sizes: '(min-width: 990px) 280px, 50vw' }}{% endif %}<span>{{ collection.title | escape }}</span></a></li>{% endfor %}</ul>
${PAGES}
{% endpaginate %}
${schema('Collections')}`,
    'sections/main-cart.liquid': `<h1>{{ 'cart.title' | t }}</h1>
{% if cart == empty %}<p>{{ 'cart.empty' | t }}</p><p><a class="lf-button" href="{{ routes.all_products_collection_url }}">{{ 'cart.continue' | t }}</a></p>{% else %}
<form action="{{ routes.cart_url }}" method="post">
  <table>
    <thead><tr><th scope="col">{{ 'cart.product' | t }}</th><th scope="col">{{ 'cart.quantity' | t }}</th><th scope="col">{{ 'cart.total' | t }}</th></tr></thead>
    <tbody>{% for item in cart.items %}<tr>
      <td>{% if item.image %}{{ item.image | image_url: width: 200 | image_tag: loading: 'lazy', alt: item.image.alt }}{% endif %}<a href="{{ item.url }}">{{ item.product.title | escape }}</a>{% unless item.product.has_only_default_variant %}<br>{{ item.variant.title | escape }}{% endunless %}{% for d in item.line_level_discount_allocations %}<br>{{ d.discount_application.title | escape }}: -{{ d.amount | money }}{% endfor %}</td>
      <td><label class="lf-hidden" for="line-{{ item.index }}">{{ 'cart.quantity' | t }}, {{ item.product.title | escape }}</label><input id="line-{{ item.index }}" type="number" name="updates[]" value="{{ item.quantity }}" min="0"><br><a href="{{ item.url_to_remove }}" aria-label="{{ 'cart.remove_item' | t: title: item.title | escape }}">{{ 'cart.remove' | t }}</a></td>
      <td>{{ item.final_line_price | money }}</td></tr>{% endfor %}</tbody>
  </table>
  <p class="lf-field"><label for="cart-note">{{ 'cart.note' | t }}</label><textarea id="cart-note" name="note" rows="3">{{ cart.note | escape }}</textarea></p>
  <p><strong>{{ 'cart.total' | t }} {{ cart.total_price | money_with_currency }}</strong><br>{{ 'cart.taxes' | t }}</p>
  <p><button class="lf-button" type="submit" name="update">{{ 'cart.update' | t }}</button> <button class="lf-button" type="submit" name="checkout">{{ 'cart.checkout' | t }}</button></p>
</form>{% endif %}
${schema('Cart')}`,
    'sections/main-search.liquid': `<h1>{{ 'search.title' | t }}</h1>
<form action="{{ routes.search_url }}" method="get" role="search"><p class="lf-field"><label for="search-page">{{ 'general.search' | t }}</label><input id="search-page" type="search" name="q" value="{{ search.terms | escape }}"></p><button class="lf-button" type="submit">{{ 'general.search' | t }}</button></form>
{% if search.performed %}{% paginate search.results by 24 %}
<p role="status">{{ 'search.results' | t: count: search.results_count, terms: search.terms | escape }}</p>
<ul class="lf-grid">{% for item in search.results %}{% if item.object_type == 'product' %}{% render 'product-card', product: item %}{% else %}<li><a href="{{ item.url }}">{{ item.title | escape }}</a></li>{% endif %}{% endfor %}</ul>
${PAGES}
{% endpaginate %}{% endif %}
${schema('Search')}`,
    'sections/main-page.liquid': `<h1>{{ page.title | escape }}</h1>\n<div>{{ page.content }}</div>\n${schema('Page')}`,
    'sections/main-404.liquid': `<h1>{{ 'general.not_found' | t }}</h1>\n<p>{{ 'general.not_found_text' | t }}</p>\n<p><a class="lf-button" href="{{ routes.root_url }}">{{ 'general.back_home' | t }}</a></p>\n${schema('Not found')}`,
    'sections/main-blog.liquid': `<h1>{{ blog.title | escape }}</h1>
{% paginate blog.articles by 12 %}<ul class="lf-grid">{% for article in blog.articles %}<li><a href="{{ article.url }}">{% if article.image %}{{ article.image | image_url: width: 720 | image_tag: loading: 'lazy', widths: '280, 400, 560, 720', sizes: '(min-width: 990px) 280px, 50vw' }}{% endif %}<span>{{ article.title | escape }}</span></a><p>{{ article.published_at | time_tag: format: 'date' }}</p></li>{% else %}<li>{{ 'general.empty' | t }}</li>{% endfor %}</ul>
${PAGES}
{% endpaginate %}
${schema('Blog')}`,
    'sections/main-article.liquid': `<article>
<h1>{{ article.title | escape }}</h1>
<p>{{ 'blog.by' | t: author: article.author }}, {{ article.published_at | time_tag: format: 'date' }}</p>
{% if article.image %}{{ article.image | image_url: width: 1500 | image_tag: widths: '360, 720, 1100, 1500', sizes: '(min-width: 1200px) 1200px, 100vw', fetchpriority: 'high' }}{% endif %}
<div>{{ article.content }}</div>
</article>
{% if blog.comments_enabled? %}<section aria-labelledby="comments"><h2 id="comments">{{ 'blog.comments' | t }}</h2>
{% paginate article.comments by 20 %}{% for comment in article.comments %}<div><p><strong>{{ comment.author | escape }}</strong>, {{ comment.created_at | time_tag: format: 'date' }}</p>{{ comment.content }}</div>{% endfor %}${PAGES}{% endpaginate %}
{% form 'new_comment', article %}{% if form.posted_successfully? %}<p role="status">{% if blog.moderated? %}{{ 'blog.moderated' | t }}{% else %}{{ 'blog.posted' | t }}{% endif %}</p>{% endif %}{{ form.errors | default_errors }}
<p class="lf-field"><label for="c-name">{{ 'blog.name' | t }}</label><input id="c-name" type="text" name="comment[author]" value="{{ form.author | escape }}" autocomplete="name" required></p>
<p class="lf-field"><label for="c-email">{{ 'blog.email' | t }}</label><input id="c-email" type="email" name="comment[email]" value="{{ form.email | escape }}" autocomplete="email" required></p>
<p class="lf-field"><label for="c-body">{{ 'blog.message' | t }}</label><textarea id="c-body" name="comment[body]" rows="5" required>{{ form.body | escape }}</textarea></p>
<button class="lf-button" type="submit">{{ 'blog.post' | t }}</button>{% endform %}</section>{% endif %}
${schema('Article')}`,
    'sections/main-password.liquid': `<h1>{{ 'password.title' | t }}</h1>
{% if shop.password_message != blank %}<p>{{ shop.password_message }}</p>{% endif %}
{% form 'storefront_password' %}{{ form.errors | default_errors }}<p class="lf-field"><label for="password">{{ 'password.password' | t }}</label><input id="password" type="password" name="password" autocomplete="current-password"></p><button class="lf-button" type="submit">{{ 'password.submit' | t }}</button>{% endform %}
${schema('Password')}`,
    'templates/product.json': template('main-product'), 'templates/collection.json': template('main-collection'), 'templates/list-collections.json': template('main-list-collections'), 'templates/cart.json': template('main-cart'), 'templates/search.json': template('main-search'), 'templates/page.json': template('main-page'), 'templates/404.json': template('main-404'), 'templates/blog.json': template('main-blog'), 'templates/article.json': template('main-article'), 'templates/password.json': template('main-password'),
    'templates/gift_card.liquid': `{% layout none %}<!doctype html>
<html lang="{{ request.locale.iso_code }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>{{ 'gift_card.title' | t }}</title>{{ 'site.css' | asset_url | stylesheet_tag }}</head>
<body><main class="lf-store">
<h1>{{ shop.name | escape }}</h1>
<p>{{ 'gift_card.balance' | t }}: {{ gift_card.balance | money }}</p>
{% if gift_card.expired or gift_card.enabled == false %}<p>{{ 'gift_card.expired' | t }}</p>{% else %}
<p>{{ 'gift_card.code' | t }}: <strong>{{ gift_card.code | format_code }}</strong></p>{% endif %}
<p><a class="lf-button" href="{{ shop.url }}">{{ 'gift_card.shop' | t }}</a></p>
</main></body></html>
`,
  };
}
