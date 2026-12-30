/**
 * Makes the word list of the spelling check: wp/site-tools/src/proofread-engine/words.gz. The result is kept with the sources,
 * so this runs only when a dictionary package or the list below changes.
 *
 * Contents after unpacking: the number of words as a 32-bit number, one byte for each word (letters
 * shared with the word before it), one byte for each word (bits 0 to 2: how rare it is, bits 3 to 6: us, uk, au, ca), two bytes
 * for each word that is not correct everywhere (how many places further its other spelling is), and the remaining letters with a
 * line break after each word.
 * Usage: node scripts/build-words.ts
 */
import fs from 'node:fs';
import path from 'node:path';
import { gzipSync } from 'node:zlib';
import { REPO_ROOT } from '../src/paths.ts';

const MODULES = path.join(REPO_ROOT, 'node_modules');
const TARGET = path.join(REPO_ROOT, 'wp/site-tools/src/proofread-engine');

/** Dictionaries, in the order of their bits. */
const VARIANTS = ['dictionary-en', 'dictionary-en-gb', 'dictionary-en-au', 'dictionary-en-ca'];

/** How rare a word is, by the smallest SCOWL list that has it. */
const RARITY: Record<string, number> = { 10: 0, 20: 1, 35: 2, 40: 3, 50: 3, 55: 4, 60: 4 };
const RAREST = 5;
const OFFENSIVE = 7;

/** Words that are newer than the dictionaries or that websites use more than books do. */
const EXTRA = `
accessorise accessorize adaptogen aioli airbnb aircon app apps artisanal autocomplete autofill backend bao barista baristas biohacking biophilic bitcoin blockchain
bokeh bouldering brioche broadband burrata cannabidiol captcha cashless changemaker changemakers changelog charcuterie chatbot chatbots checkbox checkboxes
chiropractic coworker coworkers coworking craftsmanship crowdfunded crowdfunding cryptocurrency cryptocurrencies cybersecurity dashcam decaf decluttering declutter
defence defences dropdown dropdowns ebike ebikes ebook ebooks ecommerce ecotourism edamame email emails emoji emojis esports eyewear facemask facemasks fairtrade falafel
farmstay favicon fintech flatbread flatbreads flexitarian focaccia foodie foodies footer footers freediving freelancer freelancers freemium frontend gastropub
gelato geolocation glamping glutes granola greenwashing guesthouse guesthouses gyoza halloumi hashtag hashtags healthcare homeware homewares homeschool homeschooling
homestay homestays hotspot hotspots houseplant houseplants hummus hyaluronic hygge influencer influencers infographic infographics inbox inboxes jalapeno jumpsuit
kayaking keto keyring keyrings kimchi kitesurfing kombucha lanyard lanyards leggings livestream livestreamed livestreaming livestreams login logins logout longform lookbook
macchiato macrame makerspace matcha meetup meetups metaverse microbiome microblading microbrewery microbreweries microsite mindfulness minimalistic mocktail mocktails
multichannel multilingual multimeter naan neurodivergent neurodiversity newsfeed nonprofit nonprofits offline omnichannel onboard onboarding online opt orthotics
outsource outsourced outsourcing paddleboard paddleboarding paddleboards parkrun paywall percent personalisation personalization pescatarian photobook photobooth pilates planner
playdate playlist playlists plugin plugins podcast podcaster podcasters podcasting podcasts popup popups preloved preorder preorders prosecco pushchair pushchairs quinoa
radiotherapy ramen refurb repost retinol reusable rewild rewilding roadmap roadmaps rollout screenshot screenshots selfie selfies serverless shapewear signage signup signups skincare
skydiving smartphone smartphones smartwatch smartwatches smoothie smoothies snorkelling snorkeling solopreneur sourdough souvlaki spreadsheet sriracha staycation staycations streetwear
sublet subpage subscriber sudoku sunroom superfood superfoods sustainability tagline taglines tapas telehealth telemedicine tempeh timelapse timeline timelines tiramisu
toddler toolkit toolkits topsoil touchpoint touchpoints touchscreen touchscreens tote totes trackpad treehouse treehouses unboxing underfloor unfollow upcycle upcycled upcycling upsell usability
username usernames vape vaping vegan veganism vegans videographer videographers videography vlog vlogger vloggers vlogging vlogs voicemail voicemails walkthrough walkthroughs
webcam webcams webinar webinars webpage webpages webinar webshop wellbeing wellness whiteboard whiteboards whitepaper whitepapers widescreen widget widgets wifi workflow
workflows workspace workspaces workwear yoghurts yurt yurts zine zines zoonotic
sitewide shortcode shortcodes stylesheet stylesheets inkjet ideation annum hewn formica conveyancer conveyancers underpriced underreported reproducibility decarbonise decarbonize exchangers couplers crafters esthetics hostas
groundcover eightfold API BBQ CMS CRM CSS EV FAQ GDPR HTML LED PDF QR SEO SMS UI URL UX VAT
Airbnb Android Bitcoin Bluetooth Brexit Covid Etsy Facebook GitHub Google Gutenberg Instagram Kadence LinkedIn Mailchimp Messenger Microsoft Netflix PayPal Pinterest
Shopify Skype Snapchat Spotify Substack TikTok Tripadvisor Trustpilot Twitch Uber Udemy WhatsApp Wikipedia WooCommerce WordPress YouTube
`.trim().split(/\s+/);

/** Words of other trades that owners write about, and forms the dictionaries leave out. */
const TRADES = `
asana asanas ashtanga ayurveda ayurvedic bhakti chakra chakras hatha kundalini mudra mudras prana pranayama reiki sutra sutras tantra tantric vinyasa yin yang
endodontic endodontics endodontist invisalign maxillofacial occlusal orthodontic periodontitis prosthetics prosthodontic prosthodontics prosthodontist celiac coeliac mucosa neurologic radiographs
americano arancini baklava biscotti cannoli chai choux grappa masala banoffee boulangerie burrito cacao calzone ceviche chorizo churros ciabatta crudo enchilada fajita farro fondant frangipane ganache gnocchi guacamole gyros harissa jackfruit kebab labneh laksa macaron
macarons mezze miso mozzarella nduja nigiri orzo paella pak choi patisserie patisseries pesto pho pistachio pizzeria pizzerias poke prosciutto ragu risotto romesco sambuca sashimi satay shisha tagine tahini teahouse
teahouses tempura teriyaki tzatziki udon viennoiserie wagyu wasabi yuzu zaatar
bikepacking bottom-bracket chainring chainrings chainset derailleur derailleurs dropouts drivetrain drivetrains gravel groupset groupsets handlebar handlebars headset headsets tubeless tensioned tensioning truing wheelbuilder wheelbuilding
backsplash cladding combi conservatories damp-proofing decking eaves fascia fascias fitout fitouts formwork grout grouting guttering joinery landscaper landscapers loft mirrorless pipefitter pipefitters plasterboard plasterwork repointing resealing
skirting soffit soffits softscape splashback splashbacks tiler tilers underlay uplighting uPVC woodburner woodburners woodchip woodchips woodstove woodstoves
balayage barbershop barbershops bikini blowdry botox cuticle exfoliate exfoliating exfoliation hairstylist hairstylists keratin manicurist microdermabrasion ombre parabens pedicures shellac styrene waxing
aftercare anytime childminder childminders childminding doula doulas facilitator facilitators homebuyer homebuyers leasehold letting lettings onsite offsite personalise personalize proofreader proofreading reframe reframed repurpose repurposed repurposes repurposing
reskilling skillset skillsets storytelling templated upskill upskilling wayfinding wireframe wireframed wireframes wireframing worldbuilding
`.trim().split(/\s+/).filter((word) => !word.includes('-'));

/** Words that are correct but never suggested, besides those that the dictionaries mark. */
const NEVER_SUGGESTED = new Set('arse arses bastard bastards bitch bitches bitchy chink chinks cock cocks crap craps dick dicks dyke dykes fag fagot fagots fags faggot faggots gook gooks kike kikes lech leched leches piss pissed pisses prick pricks queer queers rape raped rapes rapist rapists retard retarded retards slut sluts sperm spic spics tit tits titties titty turd turds wank wanker wankers whore whores'.split(' '));

/** Differences between British and American spelling, as British to American. */
const REGIONAL: [RegExp, string][] = [
  [/^aeroplane/, 'airplane'], [/^aerofoil/, 'airfoil'], [/^ageing/, 'aging'], [/^aluminium/, 'aluminum'], [/^artefact/, 'artifact'], [/^cheque(?=s?$|book)/, 'check'], [/^chequer/, 'checker'], [/^cos(?=y$|i)/, 'coz'],
  [/^draught/, 'draft'], [/^grey/, 'gray'], [/^haulier/, 'hauler'], [/^jewellery$/, 'jewelry'], [/^kerb/, 'curb'], [/^liquorice/, 'licorice'], [/^maths$/, 'math'], [/^mum(?=s?$|m)/, 'mom'], [/^phoney/, 'phony'], [/^plough/, 'plow'],
  [/^programme(?=s?$)/, 'program'], [/^pyjama/, 'pajama'], [/^sceptic/, 'skeptic'], [/^specialit/, 'specialt'], [/^storey$/, 'story'], [/^sulph/, 'sulf'], [/^tyre/, 'tire'], [/^ochre/, 'ocher'],
  [/our/g, 'or'], [/[ao]e/g, 'e'], [/(?<=[^aeiou])re(?=s?$)/, 'er'], [/(?<=[^aeiou])red$/, 'ered'], [/(?<=t|b)ring$/, 'ering'], [/ll/g, 'l'], [/ou(?=l[dt])/, 'o'], [/ys(?=e|i)/, 'yz'], [/c(?=[ei])/g, 's'], [/is(?=e|i|a)/g, 'iz'],
];
const american = (word: string): string => REGIONAL.reduce((text, [from, to]) => text.replace(from, to), word);

/** Every form of the words in a Hunspell dictionary, without the forms that only add 's. The value says whether the word is offensive. */
function expand(name: string): Map<string, boolean> {
  const affixes = new Map<string, { prefix: boolean; cross: boolean; rules: [cut: string, add: string, fits: RegExp][] }>();
  for (const line of fs.readFileSync(path.join(MODULES, name, 'index.aff'), 'utf8').split('\n')) {
    const [kind = '', flag = '', a = '', b = '', c] = line.trim().split(/\s+/);
    if (!/^[PS]FX$/.test(kind)) continue;
    const prefix = kind === 'PFX';
    if (c === undefined) affixes.set(flag, { prefix, cross: a === 'Y', rules: [] });
    else affixes.get(flag)!.rules.push([a === '0' ? '' : a, b === '0' ? '' : b, new RegExp(prefix ? `^${c}` : `${c}$`)]);
  }
  const words = new Map<string, boolean>();
  for (const line of fs.readFileSync(path.join(MODULES, name, 'index.dic'), 'utf8').split('\n').slice(1)) {
    const [stem = '', flags = ''] = line.trim().split('/');
    // Digits are for ordinal numbers, which the grammar rules cover.
    if (!stem || /[^\p{L}']/u.test(stem)) continue;
    const used = [...flags].filter((f) => f !== 'M').flatMap((f) => affixes.get(f) ?? []);
    const endings = used.filter((x) => !x.prefix).flatMap((x) => x.rules.filter(([cut, , fits]) => fits.test(stem) && stem.endsWith(cut)).map(([cut, add]) => ({ form: stem.slice(0, stem.length - cut.length) + add, cross: x.cross })));
    const starts = used.filter((x) => x.prefix).flatMap((x) => x.rules.map(([, add]) => add));
    for (const form of [stem, ...endings.map((e) => e.form), ...starts.flatMap((s) => [s + stem, ...endings.filter((e) => e.cross).map((e) => s + e.form)])]) words.set(form, flags.includes('!'));
  }
  return words;
}

const lists = VARIANTS.map(expand);
const rarity = new Map<string, number>();
for (const file of fs.readdirSync(path.join(MODULES, 'wordlist-english'))) {
  const level = /-words-(\d+)\.json$/.exec(file)?.[1];
  if (!level || RARITY[level] === undefined) continue;
  for (const word of JSON.parse(fs.readFileSync(path.join(MODULES, 'wordlist-english', file), 'utf8')) as string[]) rarity.set(word, Math.min(rarity.get(word) ?? RAREST, RARITY[level]!));
}

const ALL = 15;
const entries = new Map<string, number>();
for (const word of new Set(lists.flatMap((list) => [...list.keys()]))) {
  let variants = lists.reduce((sum, list, i) => sum | (list.has(word) ? 1 << i : 0), 0);
  // Names are correct everywhere, and British spelling with -ize is found in good dictionaries.
  if (/^\p{Lu}/u.test(word) || /iz(?:e[drs]?|ing|ers|able|ations?)$/.test(word)) variants = ALL;
  entries.set(word, (NEVER_SUGGESTED.has(word) || lists.some((list) => list.get(word)) ? OFFENSIVE : rarity.get(word) ?? RAREST) | (variants << 3));
}
for (const word of [...EXTRA, ...TRADES]) if (!entries.has(word)) entries.set(word, 3 | (ALL << 3));

// A word counts as foreign to a variant only where another spelling of it is the right one. "Learnt" and "ute" are fine anywhere.
const spellings = Map.groupBy(entries.keys(), american);
const other = new Map<string, string>();
for (const [word, entry] of entries) {
  const missing = ALL & ~(entry >> 3);
  const partner = missing ? spellings.get(american(word))!.find((s) => s !== word && (entries.get(s)! >> 3) & missing) : undefined;
  if (partner) other.set(word, partner);
}
for (const [word, entry] of entries) {
  const fine = ALL & ~((entries.get(other.get(word) ?? '') ?? 0) >> 3);
  entries.set(word, entry | (fine << 3));
}

const words = [...entries.keys()].sort();
const places = new Map(words.map((word, i) => [word, i]));
const steps = words.flatMap((word, i) => (entries.get(word)! >> 3 === ALL ? [] : [places.get(other.get(word)!)! - i]));
const shared = words.map((word, i) => { const before = words[i - 1] ?? ''; let n = 0; while (n < before.length && word[n] === before[n]) n++; return n; });
const head = Buffer.alloc(4);
head.writeUInt32LE(words.length);
const packed = gzipSync(Buffer.concat([head, Buffer.from(shared), Buffer.from(words.map((word) => entries.get(word)!)), Buffer.from(Int16Array.from(steps).buffer), Buffer.from(words.map((word, i) => `${word.slice(shared[i])}\n`).join(''))]), { level: 9 });
fs.writeFileSync(path.join(TARGET, 'words.gz'), packed);
console.log(`${words.length} words, ${steps.length} regional, ${Math.round(packed.length / 1024)} KB`);
