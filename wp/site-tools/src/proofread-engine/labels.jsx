/* @jsxRuntime classic */
import { __, _n, sprintf } from '@wordpress/i18n';

/** Name and reason of each rule. The simple checks have their reasons below. */
const RULES = {
	'lfst-repeated': [ __( 'Repeated words', 'liteforge-site-tools' ) ],
	'lfst-spaces': [ __( 'Double spaces', 'liteforge-site-tools' ) ],
	'lfst-pairs': [ __( 'Brackets and quotation marks without a partner', 'liteforge-site-tools' ) ],
	'lfst-long': [ __( 'Very long sentences', 'liteforge-site-tools' ) ],
	'lfst-spelling': [ __( 'Spelling', 'liteforge-site-tools' ), __( 'This word is not in the dictionary.', 'liteforge-site-tools' ) ],
	'lfst-variant': [ __( 'Spelling of another country', 'liteforge-site-tools' ), __( 'This is how the word is written in another English-speaking country.', 'liteforge-site-tools' ) ],
	'lfst-contraction': [ __( 'Missing apostrophes', 'liteforge-site-tools' ), __( 'An apostrophe is missing.', 'liteforge-site-tools' ) ],
	'lfst-article': [ __( 'A and an', 'liteforge-site-tools' ), __( 'Use “an” before a vowel sound and “a” before any other sound, and only one of “a”, “the” and “my”.', 'liteforge-site-tools' ) ],
	'lfst-agreement': [ __( 'Verbs that do not fit their subject', 'liteforge-site-tools' ), __( 'The verb does not fit its subject: “he goes”, but “they go”.', 'liteforge-site-tools' ) ],
	'lfst-verb-form': [ __( 'Wrong form of a verb', 'liteforge-site-tools' ), __( 'The verb needs another form here.', 'liteforge-site-tools' ) ],
	'lfst-could-of': [ __( 'Could of', 'liteforge-site-tools' ), __( 'It sounds like “of”, but the word is “have”.', 'liteforge-site-tools' ) ],
	'lfst-number': [ __( 'Singular and plural', 'liteforge-site-tools' ), __( 'Singular and plural are mixed up, or the word for the amount does not fit.', 'liteforge-site-tools' ) ],
	'lfst-comparison': [ __( 'Double comparison', 'liteforge-site-tools' ), __( 'The word compares already, so it needs no “more” or “most”.', 'liteforge-site-tools' ) ],
	'lfst-ordinal': [ __( 'Endings of numbers', 'liteforge-site-tools' ), __( 'The number has the wrong ending.', 'liteforge-site-tools' ) ],
	'lfst-its': [ __( 'Its and it’s', 'liteforge-site-tools' ), __( '“It’s” means “it is” or “it has”. “Its” says what belongs to it.', 'liteforge-site-tools' ) ],
	'lfst-your': [ __( 'Your and you’re', 'liteforge-site-tools' ), __( '“You’re” means “you are”. “Your” says what belongs to you.', 'liteforge-site-tools' ) ],
	'lfst-their': [ __( 'Their, there and they’re', 'liteforge-site-tools' ), __( '“Their” says what belongs to them, “there” is a place, and “they’re” means “they are”.', 'liteforge-site-tools' ) ],
	'lfst-than': [ __( 'Then and than', 'liteforge-site-tools' ), __( '“Than” compares two things. “Then” is about time.', 'liteforge-site-tools' ) ],
	'lfst-too': [ __( 'To and too', 'liteforge-site-tools' ), __( '“Too” means “also” or “more than enough”. Otherwise it is “to”.', 'liteforge-site-tools' ) ],
	'lfst-whose': [ __( 'Whose and who’s', 'liteforge-site-tools' ), __( '“Who’s” means “who is” or “who has”. “Whose” asks who something belongs to.', 'liteforge-site-tools' ) ],
	'lfst-were': [ __( 'Were, we’re and where', 'liteforge-site-tools' ), __( '“We’re” means “we are”, “where” is about a place, and “were” is the past of “are”.', 'liteforge-site-tools' ) ],
	'lfst-confused': [ __( 'Confused words', 'liteforge-site-tools' ), __( 'This word is often confused with another one that fits better here.', 'liteforge-site-tools' ) ],
	'lfst-licence': [ __( 'Licence and license, practice and practise', 'liteforge-site-tools' ), __( 'Outside the United States the noun is written with c and the verb with s.', 'liteforge-site-tools' ) ],
	'lfst-together': [ __( 'One word or two', 'liteforge-site-tools' ), __( 'This is written differently: as one word, or as separate words.', 'liteforge-site-tools' ) ],
	'lfst-phrase': [ __( 'Expressions', 'liteforge-site-tools' ), __( 'The usual expression is different.', 'liteforge-site-tools' ) ],
	'lfst-i': [ __( 'The word I', 'liteforge-site-tools' ), __( 'The word “I” is always a capital letter.', 'liteforge-site-tools' ) ],
	'lfst-month': [ __( 'Names of months', 'liteforge-site-tools' ), __( 'Names of months start with a capital letter.', 'liteforge-site-tools' ) ],
	'lfst-name': [ __( 'Names without a capital letter', 'liteforge-site-tools' ), __( 'Names of people, places, languages and days start with a capital letter.', 'liteforge-site-tools' ) ],
	'lfst-capital': [ __( 'Capital letter at the start of a sentence', 'liteforge-site-tools' ), __( 'A sentence starts with a capital letter.', 'liteforge-site-tools' ) ],
	'lfst-plural': [ __( 'Apostrophe in a plural', 'liteforge-site-tools' ), __( 'A plural has no apostrophe.', 'liteforge-site-tools' ) ],
	'lfst-mark-space': [ __( 'Spaces around punctuation', 'liteforge-site-tools' ), __( 'The space belongs after the punctuation mark, not before it.', 'liteforge-site-tools' ) ],
	'lfst-double-mark': [ __( 'Double punctuation', 'liteforge-site-tools' ), __( 'The punctuation mark is there twice.', 'liteforge-site-tools' ) ],
	'lfst-full-stop': [ __( 'Missing full stop', 'liteforge-site-tools' ), __( 'The last sentence has no full stop.', 'liteforge-site-tools' ) ],
	'lfst-question': [ __( 'Missing question mark', 'liteforge-site-tools' ), __( 'This looks like a question.', 'liteforge-site-tools' ) ],
	'lfst-wordy': [ __( 'Wordy phrases', 'liteforge-site-tools' ), __( 'This can be said in fewer or simpler words.', 'liteforge-site-tools' ) ],
};

/** Reason for a finding. */
export function reason( finding ) {
	switch ( finding.kind ) {
		case 'repeated': return __( 'The word is there twice.', 'liteforge-site-tools' );
		case 'spaces': return __( 'There is more than one space.', 'liteforge-site-tools' );
		case 'opening': return __( 'This bracket is never closed.', 'liteforge-site-tools' );
		case 'closing': return __( 'This bracket was never opened.', 'liteforge-site-tools' );
		case 'quotes': return __( 'A quotation mark seems to be missing before or after this one.', 'liteforge-site-tools' );
		/* translators: %d: number of words. */
		case 'long': return sprintf( _n( 'This sentence has %d word. Shorter sentences are easier to read.', 'This sentence has %d words. Shorter sentences are easier to read.', finding.count, 'liteforge-site-tools' ), finding.count );
		default: return RULES[ finding.rule ][ 1 ];
	}
}

/** Readable name of a rule. */
export const ruleName = ( rule ) => RULES[ rule ]?.[ 0 ] || rule;

/** Name of a language in the language of the dashboard. */
export function languageName( tag ) {
	try {
		return new Intl.DisplayNames( [ document.documentElement.lang || 'en' ], { type: 'language' } ).of( tag ) || tag;
	} catch {
		return tag;
	}
}

/** Says plainly what cannot be checked in a language other than English. */
export function unsupported( language ) {
	/* translators: %s: name of a language. */
	return sprintf( __( 'Spelling and grammar cannot be checked, because these texts are not set to English (site language: %s). Only the simple checks run: repeated words, double spaces, brackets and quotation marks, and long sentences.', 'liteforge-site-tools' ), languageName( language ) );
}

/** The sentence with the problem marked. */
export function Sentence( { finding } ) {
	if ( finding.kind === 'long' ) return <p className="lfst-proofread-sentence">{ finding.text.length > 200 ? `${ finding.text.slice( 0, 200 ) }…` : finding.text }</p>;
	return <p className="lfst-proofread-sentence">{ finding.before }<mark>{ finding.text }</mark>{ finding.after }</p>;
}
