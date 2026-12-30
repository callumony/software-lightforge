import { capital, has } from './words.js';

/**
 * Rules for English. Each one finds a mistake that can be recognised from the words around it, and leaves out every case that
 * is often correct. A pattern stands for whole words. Its replacement is text with $1 and so on, a function that gets the parts
 * of the match and returns a string or null for "correct after all", or a list of such texts.
 */

/** Patterns that begin with a clause: after a mark, at the start, or after a word that begins one. */
const CLAUSE = String.raw`(?<=^\s*|[.!?:;,(\n“"]\s*|\b(?:because|when|if|where|but|so|while|as|since|although|though|until|unless|once|after|before|that|which|whether|how|what|why) )`;

/** Patterns at the start of a sentence. */
const START = String.raw`(?<=^\s*|[.!?\n“"]\s+)`;

/** Things that belong to somebody. Words that are also verbs or adjectives in such places are missing on purpose. */
const OWNED = 'own|account|address|advice|age|appointment|baby|bathroom|bedroom|booking|boss|brand|browser|budget|business|car|child|children|choice|classes|clients|colleagues|company|computer|customers|daughter|data|details|dog|dogs|email|employees|event|experience|eyes|expertise|family|feedback|feet|files|food|friend|friends|furniture|garden|goals|guests|hair|hands|head|health|house|husband|ideas|inbox|information|instructions|insurance|job|journey|kids|kitchen|knowledge|life|lives|location|logo|luggage|message|money|name|names|needs|neighbours|neighbors|opinion|order|parents|partner|passport|password|payment|pet|pets|phone|products|project|property|questions|requirements|room|school|services|skills|skin|son|staff|store|students|style|suppliers|team|teeth|tickets|website|wedding|wife|work|workshop';

/** Verbs that often follow "to". */
const VERBS = 'add|arrange|ask|avoid|be|become|begin|book|bring|build|buy|call|change|check|choose|come|contact|cook|create|discuss|do|drive|eat|enjoy|ensure|explain|explore|find|follow|get|give|go|grow|have|hear|help|hire|improve|join|keep|know|learn|leave|let|make|meet|move|offer|order|pay|plan|prepare|protect|provide|reach|read|receive|relax|remember|say|see|sell|send|share|show|sit|sleep|speak|spend|start|stay|stop|support|take|talk|tell|think|travel|try|understand|use|visit|wait|walk|work|write';

/** Verbs that need an s after he, she and it. Verbs whose past looks the same are missing on purpose. */
const BASES = 'allow|appear|become|begin|believe|belong|bring|buy|come|contain|create|depend|do|drive|eat|enjoy|explain|feel|get|give|go|grow|happen|have|help|include|keep|know|learn|like|live|look|love|make|mean|meet|need|pay|play|offer|provide|remain|require|run|say|see|seem|sell|sleep|speak|start|stay|teach|support|take|tell|think|use|want|work|write';

/** The form of a verb after he, she and it. */
const plus = ( verb ) => ( verb === 'have' ? 'has' : /(?:o|ss|sh|ch|x)$/.test( verb ) ? `${ verb }es` : /[^aeiou]y$/.test( verb ) ? `${ verb.slice( 0, -1 ) }ies` : `${ verb }s` );

/** The form of a verb after we, you and they. */
const minus = ( verb ) => ( { is: 'are', was: 'were', has: 'have', "isn't": "aren't", "wasn't": "weren't", "hasn't": "haven't", "doesn't": "don't", does: 'do', goes: 'go' }[ verb ] || verb.replace( /s$/, '' ) );

/** Forms with s that are verbs only, and their base form. */
const THIRD = Object.fromEntries( `${ BASES }|choose|find|sit|understand|wait`.split( '|' ).filter( ( verb ) => ! /^(?:do|drive|look|love|like|need|offer|play|sell|start|stay|support|use|work)$/.test( verb ) ).map( ( verb ) => [ plus( verb ), verb ] ) );

/** Past forms that are mixed up with the participle or the base form. */
const PAST = {
	ate: [ 'eat', 'eaten' ], became: [ 'become', 'become' ], began: [ 'begin', 'begun' ], broke: [ 'break', 'broken' ], came: [ 'come', 'come' ], chose: [ 'choose', 'chosen' ], did: [ 'do', 'done' ],
	drank: [ 'drink', 'drunk' ], drove: [ 'drive', 'driven' ], fell: [ 'fall', 'fallen' ], flew: [ 'fly', 'flown' ], forgot: [ 'forget', 'forgotten' ], gave: [ 'give', 'given' ], grew: [ 'grow', 'grown' ],
	knew: [ 'know', 'known' ], ran: [ 'run', 'run' ], rode: [ 'ride', 'ridden' ], sang: [ 'sing', 'sung' ], saw: [ 'see', 'seen' ], spoke: [ 'speak', 'spoken' ], swam: [ 'swim', 'swum' ],
	threw: [ 'throw', 'thrown' ], took: [ 'take', 'taken' ], went: [ 'go', 'gone' ], wore: [ 'wear', 'worn' ], wrote: [ 'write', 'written' ],
};
const PAST_ONLY = { bought: 'buy', brought: 'bring', caught: 'catch', felt: 'feel', found: 'find', got: 'get', had: 'have', heard: 'hear', kept: 'keep', left: 'leave', lost: 'lose', made: 'make', met: 'meet', paid: 'pay', said: 'say', sent: 'send', sold: 'sell', spent: 'spend', taught: 'teach', thought: 'think', told: 'tell', understood: 'understand', won: 'win' };

const DOUBLE_COMPARISON = 'better|bigger|brighter|cheaper|cleaner|clearer|closer|colder|cooler|easier|faster|fresher|greater|happier|harder|healthier|heavier|higher|larger|lighter|longer|lower|newer|nicer|older|quicker|quieter|richer|safer|shorter|simpler|slower|smaller|smarter|smoother|softer|stronger|taller|thicker|thinner|tighter|warmer|wider|worse|younger';

/** Things that can be counted, in the singular. */
const COUNTED = { thing: 'things', place: 'places', way: 'ways', reason: 'reasons', product: 'products', company: 'companies', restaurant: 'restaurants', hotel: 'hotels', student: 'students', member: 'members', person: 'people', problem: 'problems', town: 'towns', city: 'cities', team: 'teams', day: 'days', week: 'weeks', month: 'months', year: 'years', hour: 'hours', minute: 'minutes', service: 'services', garden: 'gardens', customer: 'customers', client: 'clients', item: 'items', page: 'pages', room: 'rooms', house: 'houses', event: 'events', question: 'questions', guest: 'guests', visitor: 'visitors', child: 'children', tree: 'trees', plant: 'plants', idea: 'ideas', mistake: 'mistakes', mile: 'miles', pound: 'pounds' };
const SINGULAR = Object.keys( COUNTED ).join( '|' );
const PLURAL = Object.values( COUNTED ).join( '|' );

/** The singular of a thing that can be counted. */
const single = ( word ) => Object.keys( COUNTED ).find( ( key ) => COUNTED[ key ] === word.toLowerCase() );

const NUMBERS = 'two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|fifteen|twenty|thirty|forty|fifty|many|several|few|both';

/** Words that end in s and are not plural, although a shorter word looks like their singular. */
const NOT_PLURAL = /ss$|ics$|^(?:always|bus|gas|goods|means|news|premises|series|species|summons|works)$/i;

/** Whether a word is the plural of another one. */
const isPlural = ( word ) => word === word.toLowerCase() && ! NOT_PLURAL.test( word ) && ( has( word.slice( 0, -1 ) ) || has( word.replace( /ies$/, 'y' ) ) || has( word.replace( /es$/, '' ) ) );

/** Removes the ending of a regular past form when that leaves a word. */
function baseOf( word ) {
	const lower = word.toLowerCase();
	if ( ! lower.endsWith( 'ed' ) || lower.endsWith( 'eed' ) ) return null;
	const stem = lower.slice( 0, -2 );
	const forms = [ lower.endsWith( 'ied' ) ? `${ stem.slice( 0, -1 ) }y` : stem, stem + 'e', /(.)\1$/.test( stem ) ? stem.slice( 0, -1 ) : '' ];
	return forms.find( ( form ) => form.length > 2 && has( form ) ) || null;
}

/** Words that need "an" although they start with a consonant, and the other way round. Initials are left alone. */
const SOUNDS_LIKE_VOWEL = /^(?:hour|honest|honou?r|heir)/i;
const SOUNDS_LIKE_CONSONANT = /^(?:uni(?![mn])|us(?:e|u|a)|eu|ewe|ew(?:e|er)s?$|one(?:$|[-'s])|once|ubiq|ut(?:e|il|op)|ur(?:an|in|ol|et)|ufo|uk|uga|ouija|oui)/i;
const EITHER = /^(?:h(?:istor|otel|abit|yster|orr|ilar|erb|omage)|u$|url|sql|faq|x-)/i;

/** Chooses between a and an. */
function article( match, used, next ) {
	if ( EITHER.test( next ) || next === next.toUpperCase() && /\p{L}/u.test( next ) ) return null;
	const vowel = /^\d/.test( next ) ? /^(?:8\d{0,2}|11|18)(?!\d|[.,]\d{3})/.test( next ) : SOUNDS_LIKE_VOWEL.test( next ) || ( /^[aeiou]/i.test( next.normalize( 'NFD' ) ) && ! SOUNDS_LIKE_CONSONANT.test( next ) );
	return vowel === ( used.toLowerCase() === 'an' ) ? null : `${ vowel ? 'an' : 'a' } ${ next }`;
}

/** Things that are never counted with s. */
const UNCOUNTED = { advices: 'advice', accomodations: 'accommodation', equipments: 'equipment', furnitures: 'furniture', homeworks: 'homework', informations: 'information', luggages: 'luggage', softwares: 'software', knowledges: 'knowledge', feedbacks: 'feedback', sceneries: 'scenery', trainings: 'training' };

/** Contractions without their apostrophe. Those that are also other words are found by their neighbours. */
const CONTRACTIONS = { aint: "ain't", arent: "aren't", cant: "can't", couldnt: "couldn't", couldve: "could've", didnt: "didn't", doesnt: "doesn't", dont: "don't", hadnt: "hadn't", hasnt: "hasn't", havent: "haven't", heres: "here's", hes: "he's", im: "I'm", isnt: "isn't", itll: "it'll", ive: "I've", shes: "she's", shouldnt: "shouldn't", shouldve: "should've", thats: "that's", theres: "there's", theyll: "they'll", theyre: "they're", theyve: "they've", wasnt: "wasn't", werent: "weren't", weve: "we've", whats: "what's", wheres: "where's", wont: "won't", wouldnt: "wouldn't", wouldve: "would've", youll: "you'll", youre: "you're", youve: "you've" };

/** Verbs written as one word although only the noun is. */
const TWO_WORDS = { setup: 'set up', login: 'log in', signup: 'sign up', logout: 'log out', cleanup: 'clean up' };

/** The rules by name: the choice on the settings screen they belong to, and what they look for. */
export const RULES = {
	contraction: { kind: 'spelling', find: [
		[ `(${ Object.keys( CONTRACTIONS ).join( '|' ) })`, ( match, word ) => ( word === word.toUpperCase() ? null : CONTRACTIONS[ word.toLowerCase() ] ) ],
		[ `${ START }lets (?=(?:be|do|face|find|get|go|have|look|make|say|see|start|take|talk|try)\\b)`, "let's " ],
		[ `${ START }(I)(d|ll) (?=(?:also |never |always |really |just )?(?:be|call|get|go|have|like|love|need|prefer|recommend|send|suggest|try)\\b)`, "I'$2 " ],
		[ `${ START }well (?=(?:be (?:back|in touch|there|happy|closed|open)|get back|let you know|see you)\\b)`, "we'll " ],
	] },
	article: { kind: 'grammar', find: [
		[ String.raw`(?<!\b(?:vitamin|plan|option|grade|hepatitis|part|step|section|level|class|series|group|type|category|appendix) )(a|an) (?!(?:a|an|and|are|as|at|e|i|if|in|is|it|o|of|on|or|u)[^a-zà-ÿ])([a-zà-ÿ\d][a-zà-ÿ\d'-]*)`, article ],
		[ String.raw`(?<=[a-zà-ÿ,] )(a|an) (the|this|that|my|our|your|his|her|their|its)(?= [a-zà-ÿ])`, [ '$2', '$1' ] ],
		[ String.raw`(?<=[a-zà-ÿ,] )(the|my|our|your|their) (a|an)(?= [a-zà-ÿ])(?! (?:la|priori)\b)`, [ '$1', '$2' ] ],
	] },
	agreement: { kind: 'grammar', find: [
		[ `(?:${ CLAUSE }(he|she|it)|(?<=\\band )(it)) (${ BASES })(?! (?:not|be|(?:or|and) (?:he|she|it))\\b)`, ( match, who, it, verb ) => `${ who || it } ${ plus( verb.toLowerCase() ) }` ],
		[ `(?<!\\b(?:do|does|did|make|makes|made|let|lets) )(he|she|it) (don't|do not)`, ( match, who, verb ) => `${ who } ${ verb.toLowerCase() === 'do not' ? 'does not' : "doesn't" }` ],
		[ `(?<=^\\s*|[.!?:;,(\\n]\\s*|[a-zà-ÿ] )(?<!\\b(?:of|who|than|to|for|with|about|from) )(we|they) (is|was|has|isn't|wasn't|hasn't|doesn't|does|goes|makes|needs|wants|comes|takes|gives|says|thinks|knows|provides|gets|loves|uses|sells)`, ( match, who, verb ) => `${ who } ${ minus( verb.toLowerCase() ) }` ],
		[ `${ CLAUSE }(you) (is|was|has|isn't|wasn't|hasn't|doesn't|does|goes|makes|needs|wants|comes|takes|gets|loves)`, ( match, who, verb ) => `${ who } ${ minus( verb.toLowerCase() ) }` ],
		[ `(?<=^\\s*|[.!?:;,(\\n]\\s*|[a-zà-ÿ] )(I) (is|has|does|doesn't|hasn't|goes|makes|needs|wants|thinks|knows|loves)`, ( match, who, verb ) => `I ${ verb.toLowerCase() === 'is' ? 'am' : minus( verb.toLowerCase() ) }` ],
		[ `${ START }((?:the|our|your|many|most|some|these|those|all) )?(people|children|men|women) (is|was|has|isn't|wasn't|hasn't|doesn't|does)`, ( match, before, who, verb ) => `${ before || '' }${ who } ${ minus( verb.toLowerCase() ) }` ],
		[ `${ START }(the|our|your|my|their|these|those|all|most|many) (${ PLURAL }|products|prices|details|staff members|results|photos|images|workshops|courses|classes|tickets|rules) (is|was|has|isn't|wasn't|hasn't|doesn't)`, ( match, before, who, verb ) => `${ before } ${ who } ${ minus( verb.toLowerCase() ) }` ],
		[ `${ START }(the|our|your|my|their) ([a-z]{3,}s) (is|was|has|isn't|wasn't|hasn't|doesn't)`, ( match, before, who, verb ) => ( isPlural( who ) ? `${ before } ${ who } ${ minus( verb.toLowerCase() ) }` : null ) ],
		[ `${ START }((?:every|each) (?!of\\b)[a-z]+(?: (?!and\\b|or\\b|of\\b)[a-z]+)?) (have|are|were)`, ( match, who, verb ) => `${ who } ${ { have: 'has', are: 'is', were: 'was' }[ verb.toLowerCase() ] }` ],
		[ `(?<!\\b(?:of|to|with|for|from|in|than|about|by) )(these|those) (is|was|has)`, ( match, who, verb ) => `${ who } ${ minus( verb.toLowerCase() ) }` ],
		[ `${ START }(this) (are|were|have)`, ( match, who, verb ) => [ `${ who } ${ { are: 'is', were: 'was', have: 'has' }[ verb.toLowerCase() ] }`, 'these ' + verb ] ],
		[ `there (is|was|isn't|wasn't) (?!many an? )(?=(?:${ NUMBERS }|various|numerous|lots of) (?!or\\b))(?!(?:few|five|six) (?:star|bed))`, ( match, verb ) => `there ${ minus( verb.toLowerCase() ) } ` ],
		[ `there's (?=(?:two|three|four|five|six|seven|eight|nine|ten|many|several) (?:${ PLURAL }|people)\\b)`, 'there are ' ],
		[ `(everyone|everybody|someone|somebody|nobody|anybody|anyone|everything|nothing|each of (?:them|us|these|(?:our|the|my|your|their) [a-zà-ÿ]+)) (are|were|have|don't)(?= (?!(?:they|we|you)\\b))(?<!\\b(?:does|did|do|will|would|can|could|should|let|if|as) (?:everyone|everybody|someone|somebody|nobody|anybody|anyone|everything) (?:have|were))`, ( match, who, verb ) => `${ who } ${ { are: 'is', were: 'was', have: 'has', "don't": "doesn't" }[ verb.toLowerCase() ] }` ],
	] },
	'verb-form': { kind: 'grammar', find: [
		[ `(?<!\\b(?:ever|never|everything|all|what|that|which|who)(?: [a-zà-ÿ]+)? )(have|has|had|haven't|hasn't|hadn't|i've|we've|you've|they've)( (?:never|ever|just|already|recently|always|also|not|only|finally))? (${ Object.keys( PAST ).join( '|' ) })(?! (?:blade|dust)s?\\b)`, ( match, have, middle, verb ) => `${ have }${ middle || '' } ${ PAST[ verb.toLowerCase() ][ 1 ] }` ],
		[ `(did not|do not|does not|did|didn't|don't|doesn't|does|couldn't|could|wouldn't|would|won't|can't|cannot|should|shouldn't|must|might)( (?:not|never|always|also|really|just|even))? (${ Object.keys( PAST ).concat( Object.keys( PAST_ONLY ) ).join( '|' ) })`, ( match, helper, middle, verb ) => `${ helper }${ middle || '' } ${ ( PAST[ verb.toLowerCase() ]?.[ 0 ] || PAST_ONLY[ verb.toLowerCase() ] ) }` ],
		[ `(?<=\\b(?:to|will|can) )(ate|became|began|came|chose|drank|drove|flew|forgot|gave|grew|knew|rode|sang|spoke|swam|threw|took|went|wrote|brought)`, ( match, verb ) => PAST[ verb.toLowerCase() ]?.[ 0 ] || PAST_ONLY[ verb.toLowerCase() ] ],
		[ `(?<=\\b(?:didn't|doesn't|don't|did not|does not|do not|did (?:I|you|he|she|it|we|they)|couldn't|won't|can't|cannot|wouldn't|shouldn't) )([a-zà-ÿ]{2,}ed)(?! (?:[a-zà-ÿ]+ )?(?:goods|items)\\b)`, ( match, verb ) => baseOf( verb ) ],
		[ `(?<!\\b(?:have|has|had|having|haven't|hasn't|hadn't|ever|and|be|is|are|was|were|not|as|to|of|by|with|for) (?:n[eo]t? )?)(I|we|they|he|she|you) (seen|done|been|gone|taken|written|eaten|given|spoken|begun|chosen)(?! by\\b)`, ( match, who, verb ) => { const past = Object.keys( PAST ).find( ( key ) => PAST[ key ][ 1 ] === verb.toLowerCase() ); const have = /^s?he$/i.test( who ) ? 'has' : 'have'; return [ ...( past ? [ `${ who } ${ past }` ] : [] ), `${ who } ${ have } ${ verb }` ]; } ],
		[ `(looking|look|looks|looked) forward to (see|hear|meet|welcome|speak|receive|work with|help) (?=(?:from|you|your|to|with|it|them|everyone|all|new|our|the)\\b)`, ( match, look, verb ) => `${ look } forward to ${ verb.toLowerCase().replace( /^[a-zà-ÿ]+/u, ( word ) => ( word.endsWith( 'e' ) && word !== 'see' ? `${ word.slice( 0, -1 ) }ing` : `${ word }ing` ) ) } ` ],
		[ `(can|could|would|should|must|might|cannot|can't|couldn't|wouldn't|shouldn't|won't|don't|didn't|doesn't) (${ Object.keys( THIRD ).join( '|' ) })`, ( match, helper, verb ) => `${ helper } ${ THIRD[ verb.toLowerCase() ] }` ],
		[ `((?:work|works|worked|working|sings|sang|plays|played|sleeps|slept|performs|fits|runs) (?:very |really |so |pretty )?)good(?=[.!,]|$)`, '$1well' ],
		[ `suppose to(?= (?:${ VERBS })\\b)`, 'supposed to' ],
		[ `(?<=\\b(?:I|we|they|he|she|it|there) )use to (?=(?:be|live|love|go|have|think|belong)\\b)`, 'used to ' ],
		[ `(?<=\\b(?:want|wants|need|needs|like|love|able|going|ready|happy|easy|how|used|order|try|trying) )to (going|making|getting|having|seeing|buying|doing|finding|helping|taking)`, ( match, verb ) => ( /^used/i.test( match ) ? null : `to ${ { going: 'go', making: 'make', getting: 'get', having: 'have', seeing: 'see', buying: 'buy', doing: 'do', finding: 'find', helping: 'help', taking: 'take' }[ verb.toLowerCase() ] }` ) ],
	] },
	'could-of': { kind: 'grammar', find: [
		[ `(could|should|would|must|might|couldn't|shouldn't|wouldn't) of(?! course\\b)`, '$1 have' ],
		[ `(could|should|would|must|might) a (?=(?:been|done|gone|had|made|seen)\\b)`, '$1 have ' ],
	] },
	number: { kind: 'grammar', find: [
		[ `(one of (?:the|our|my|your|their|his|her)(?: (?:best|largest|biggest|oldest|finest|nicest|greatest|smallest|busiest|favourite|favorite|first|few|main|only|many|most [a-zà-ÿ]+))?) (${ SINGULAR })(?=[.,!?;]|$| (?:in|to|for|on|that|is|of|and|we|I|at|with|where|you|was)\\b)`, ( match, before, word ) => `${ before } ${ COUNTED[ word.toLowerCase() ] }` ],
		[ `(${ NUMBERS }|these|those|various|numerous) (${ SINGULAR })(?=[.!?;]|$| (?:ago|later|after|before|away|of|in|is|are|was|were|have|will|can|who|that|which)\\b)`, ( match, before, word ) => `${ before } ${ COUNTED[ word.toLowerCase() ] }` ],
		[ `((?:[2-9]|[1-9]\\d+) )(day|week|month|year|hour|minute|person)(?=[.!?;]|$| (?:ago|later|after|before|of)\\b)`, ( match, before, word ) => before + COUNTED[ word.toLowerCase() ] ],
		[ `(this|every|each|another) (${ PLURAL })(?! (?:of|to|for)\\b)`, ( match, before, word ) => ( before.toLowerCase() === 'this' ? [ `these ${ word }`, `this ${ single( word ) }` ] : /^(?:every|another)$/i.test( before ) && /^(?:people|days|weeks|months|years|hours|minutes)$/i.test( word ) && before.toLowerCase() === 'another' ? null : `${ before } ${ single( word ) }` ) ],
		[ `(these|those) (kind|type|sort) of`, '$1 $2s of' ],
		[ `(${ Object.keys( UNCOUNTED ).join( '|' ) })`, ( match, word ) => UNCOUNTED[ word.toLowerCase() ] ],
		[ `(?<!\\b(?:so|too|how|as|that|this|very) )much (?=(?:${ PLURAL })\\b)`, 'many ' ],
		[ `how much (?=(?:${ PLURAL })\\b)(?!days?\\b)`, 'how many ' ],
		[ `amount of (?=(?:${ PLURAL })\\b)`, 'number of ' ],
		[ `less (?=(?:people|customers|clients|visitors|guests|items|mistakes|products|pages|questions|students)\\b)`, 'fewer ' ],
	] },
	comparison: { kind: 'grammar', find: [
		[ `(?:more|most) (${ DOUBLE_COMPARISON })(?!-)`, '$1' ],
		[ `(?:more|most) (best|biggest|cheapest|easiest|fastest|finest|greatest|happiest|highest|largest|nicest|oldest|strongest|worst)`, '$1' ],
	] },
	ordinal: { kind: 'punctuation', find: [
		[ String.raw`(\d*)(st|nd|rd|th)`, ( match, digits, ending ) => { const right = /1\d$/.test( digits ) ? 'th' : [ 'th', 'st', 'nd', 'rd' ][ digits.slice( -1 ) ] || 'th'; return ! digits || ending.toLowerCase() === right ? null : digits + right; } ],
	] },
	its: { kind: 'words', find: [
		[ `its (?=(?:a|an|the|been|not(?! [a-zà-ÿ]+ing\\b)|also|going to|too|because|always|never|really|okay|got|time to|time for|worth (?:a|the|it|noting|visiting|remembering|checking)|up to|all about|important|easy|hard|difficult|impossible|possible|likely|clear|true|great) )(?!(?:great|important|easy|likely|possible|hard|difficult|clear|true) (?!to |that |for ))(?!all about (?:face)\\b)`, "it's " ],
		[ `${ START }its (great|good|nice|easy|free|simple|fun|lovely|beautiful|amazing|perfect|late|early|raining|sunny|cold|hot|true|closed|open)(?=[.!,]|$)`, "it's $1" ],
		[ `it's (?=(?:${ OWNED })\\b)(?!(?:work|business|food|data|school|insurance|furniture|money|health|information|people)\\b)`, 'its ' ],
		[ `(?<=\\b(?:in|on|with|by|from|at|under|of|into|within|behind|inside|lost|reached) )it's (?!(?:a|an|the|as|no|now|some|one|what|how|why|where|here|there|still|even|quite|never|my|our|your|his|her|their|on|in|at|for|good|great|nice|been|not|going|too|also|just|only|time|always|because|that|you|we|I|all|important|worth|really|very|so|like|about|more|less|better|best|easy|hard|possible|[a-zà-ÿ]+ing)\\b)(?=[a-zà-ÿ])`, 'its ' ],
		[ `it's (?=(?:tail|wings|doors|roots|leaves|walls|roof|origins|founder|users|members|surroundings|shape|size|appearance|strength|flavou?r|reputation|contents)\\b)`, 'its ' ],
		[ `its'(?![a-zà-ÿ])`, 'its' ],
	] },
	your: { kind: 'words', find: [
		[ `your (?=(?:going to|not(?! [a-zà-ÿ]+ing\\b)|the|a|an|looking (?:for|to|at)|able to|unable to|invited|allowed|interested in|ready to|happy with|unhappy with|responsible for|sure|probably|always|never|welcome to|here|too|very (?:welcome|lucky|kind|good at)|in (?:the|a|good|safe|luck)|on (?:the|a|your)|at (?:the|a|home)|unsure|planning (?:a|to|on)|thinking (?:of|about)|trying to|worried|about to)\\b)(?!the one\\b)`, "you're " ],
		[ `your (welcome|right|wrong|amazing|awesome|joking)(?=[.!,]|$)`, "you're $1" ],
		[ `you're (?=(?:${ OWNED })\\b)(?!(?:family|work|food|business|store|house)\\b(?! (?:is|was|and|to|or|for|with|in)\\b))`, 'your ' ],
		[ `your self(?=[.,!?;]|$| (?:to|in|at|with|on|and|or|a|the|for)\\b)`, 'yourself' ],
	] },
	their: { kind: 'words', find: [
		[ `(?<!\\b(?:is|are|was|were|isn't|aren't|be|been|will|if|when|while|as) )there (?=(?:${ OWNED })\\b)(?!(?:staff|information|data|food|work|advice|insurance|furniture|children|parents|life|classes|services|products|questions|money|feedback|health|tickets|event|friends|family|students|guests|customers)\\b(?! (?:is|are|was|were|and|has|have|to|with|from)\\b))`, 'their ' ],
		[ `(?<=\\b(?:of|with|for|from|about|to|by|love|enjoy|bring|use|visit|change|improve|make|help|support) )there (?=(?:${ OWNED })\\b)`, 'their ' ],
		[ `they're (?=(?:${ OWNED })\\b)(?!(?:family|work|food|business|friends|pets|parents|children|staff|kids|students|guests|customers)\\b)`, 'their ' ],
		[ `(?:their|they're) (?=(?:is|are|was|were|isn't|aren't|wasn't|weren't|has been|have been|will be|must be|may be|might be|can be|should be)\\b)`, 'there ' ],
		[ `their (?=(?:going to|not(?! [a-zà-ÿ]+ing\\b)|trying to|looking for|looking to|happy to|able to|ready to|a|an|the|always|never|very (?:good|friendly|helpful|kind)|really|also)\\b)`, "they're " ],
		[ `(?<!\\b(?:is|are|was|were|be|been) )there (?=(?:going to|not going|not able|trying to|able to|happy to|ready to)\\b)`, "they're " ],
		[ `(?<=\\b(?:over|in|out|up|down|get|got|go|going|been|went|live|lives|stay|stayed|be|meet you|see you|seeing you|meeting you) )their(?=[.!?,;]|$)`, 'there' ],
		[ `(?:their|there|they're) ?sel(?:f|ves)`, 'themselves' ],
	] },
	than: { kind: 'words', find: [
		[ `((?:${ DOUBLE_COMPARISON }|less|fewer|rather|other)) then (?=[a-zà-ÿ]|\\d)(?!(?:we|you|I|they|it|he|she|add|go|the next)\\b)`, '$1 than ' ],
		[ `(${ DOUBLE_COMPARISON }|less|fewer|rather|other|more) then (?=(?:we|you|I|they|it|he|she) (?:expected|thought|did|do|does|was|were|is|are|could|can|need|needed|hoped|had|have|ever|used to)\\b)`, '$1 than ' ],
		[ `more then (?=(?:a|an|\\d+|one|two|three|four|five|ten|twenty|just|any|ever|enough|half|most|happy|welcome|that|this|\\d)(?![a-zà-ÿ]))`, 'more than ' ],
		[ `((?:more|less) [a-zà-ÿ]+(?:ful|ive|ous|able|ible|ant|ent|ing|ed|ly)) then (?=[a-zà-ÿ]|\\d)`, '$1 than ' ],
		[ `(and|since|back|by|just|until) than(?=[ ,.])(?! (?:any|the|that|those|a|ever)\\b)`, '$1 then' ],
		[ `${ START }than (?=(?:we|you|I|they|it|he|she|add|go|the|click|choose|send|press)\\b)`, 'then ' ],
	] },
	too: { kind: 'words', find: [
		[ `(?<=\\b(?:is|are|was|were|be|been|it's|that's|they're|you're|way|far|not|has|have|had|got|spend|cost|costs|paid|seems|looks|feels|never) )to (?=(?:much|many|little|few|big|small|late|early|long|short|hard|easy|expensive|high|low|busy|old|young|good|bad|hot|cold|far|fast|slow|often|soon)\\b)(?!(?:long|short|little|high|low|old|young|good|late|early|hard|far) (?:[a-zà-ÿ]+s|term|distance|haul|\\d)\\b)`, 'too ' ],
		[ `(?<=\\b(?:me|you|us) )to(?=[.!]|$)(?<=^\\s*(?:me|you) to|\\b(?:love|for|thank|see|and) (?:me|you|us) to)`, 'too' ],
		[ `(?<=\\b(?:want|wants|need|needs|have|has|able|going|how|used|ready|try|trying|happy|hope|hoping|plan|easy|hard|order|free|likely|need|welcome|love|like|here) )too (?=(?:${ VERBS })\\b)`, 'to ' ],
	] },
	whose: { kind: 'words', find: [
		[ `who's (?=(?:${ OWNED }|job|idea|turn|fault|bag|coat|keys|shoes|book)\\b)(?!(?:work|staff|family)\\b)`, 'whose ' ],
		[ `who's (?=[a-z]+s (?:are|were|have)\\b)`, 'whose ' ],
		[ `whose (?=(?:going|been|coming|not|the|a|an|always|there|that|got|ready|next to)\\b)`, "who's " ],
	] },
	were: { kind: 'words', find: [
		[ `${ START }where (open|closed|proud|happy|delighted|excited|based|hiring)(?= )(?![^.!?]*\\?)`, "we're $1" ],
		[ `${ START }were (?=(?:open|closed|here|proud|happy|delighted|pleased|excited|passionate|always|based|located|looking|going|committed|hiring|not|a|an|the [a-zà-ÿ]+est) )(?![^.!?]*\\?)`, "we're " ],
		[ `(we|they|you) where(?= (?!(?:to|the|it|we|you|they|he|she|I)\\b)[a-zà-ÿ])`, '$1 were' ],
		[ `(?<=\\b(?:know|knows|see|find|ask|exactly|place|decide|shows?) )were (?=(?:to|you|we|the|it|they|your)\\b)`, 'where ' ],
		[ `${ START }were (?=(?:is|are|do|does|can|to)\\b)`, 'where ' ],
		[ `we're (?=(?:is|are|was|were|made|founded|established|built) )`, ( match ) => match.replace( /'/, '' ).replace( /^were/i, 'were' ) ],
	] },
	confused: { kind: 'words', find: [
		[ `(?<=\\b(?:an|the|no|any|little|big|side|positive|negative|full|immediate|lasting|take|takes|took|into|adverse|huge|greenhouse) )affect(s?)(?! (?:you|your|the|how|our|their|people|every)\\b)`, 'effect$1' ],
		[ `(?<=\\b(?:will|can|could|may|might|would|to|not|doesn't|don't|won't|didn't|cannot|adversely|directly|negatively|really) )effect (?=(?:the|your|you|our|my|their|his|her|us|how|this|these|me|it|people|every)\\b)(?!the change)`, 'affect ' ],
		[ `effected (?=by\\b)|(?<=\\b(?:badly|greatly|directly|adversely|not|been|negatively) )effected`, ( match ) => match.replace( /^e/, 'a' ).replace( /^E/, 'A' ) ],
		[ `(?<=\\b(?:to|will|can|could|don't|didn't|might|may|not|you|we|they|would|never|or) )loose (?=(?:your|you|my|our|the|a|any|all|weight|money|time|it|his|her|their|customers|data|interest|track|sight|hope|control|business|sales|patience)\\b)`, 'lose ' ],
		[ `loosing`, 'losing' ],
		[ `(?<=\\b(?:too|come|came|break|broke|a) )lose(?! (?:the|your|weight|a|some)\\b)`, 'loose' ],
		[ `(?<=\\b(?:please|strongly|can|will|would|always|we'd|I'd|we|I) )advice (?=(?:you|that|on|our|against|people|all|customers)\\b)|(?<=\\bto )advice (?=(?:you|on whether|against|our|customers)\\b)`, 'advise ' ],
		[ `(?<=\\b(?:some|any|good|our|your|the|expert|legal|free|professional|helpful|more|piece of|my|further|friendly|practical|medical|financial) )advise(?! (?:you|that|us|me|on whether|against)\\b)`, 'advice' ],
		[ `(?<=\\b(?:we|to|will|can|cannot|don't|also|gladly|happily|only|not) )except (?=(?:all|cash|cards?|payments?|credit|debit|new|your|no|any|bookings|orders|returns|applications|pets|dogs|donations|both|most)\\b)`, 'accept ' ],
		[ `(?<=\\b(?:everyone|everything|everybody|nothing|all|days?|weeks?|months?) )accept (?=(?:for|on|the|those|that|sundays?|mondays?|bank)\\b)|${ START }accept (?=for\\b)`, 'except ' ],
		[ `(?<=\\b(?:know|knows|see|decide|sure|matter|wonder|wondering|ask|tell|unsure|determine|question|regardless of|on|depends on) )weather (?=(?:you|it|we|they|the|or|to|he|she|I|your|a|this)\\b)|weather (?=or not\\b)`, 'whether ' ],
		[ `(?<=\\b(?:bad|good|hot|cold|wet|nice|sunny|warm|stormy|winter|summer|lovely|british) )whether(?! (?:or|it|you|we|they)\\b)`, 'weather' ],
		[ `(a|very|nice and|peace and|so) quite(?=[.,!?]|$| (?:corner|place|spot|street|village|area|road|room|night|evening|life|time|location|lane|town|part|and)\\b)`, '$1 quiet' ],
		[ `quite (?=(?:corner|place|spot|street|village|area|road|room|location|lane|town)s?\\b)`, 'quiet ' ],
		[ `quite (?=(?:at (?:night|times|weekends|the weekend|lunchtime)|in (?:winter|summer|the (?:mornings?|evenings?|afternoons?|week))|during|after)\\b)`, 'quiet ' ],
		[ `quiet (?=(?:a (?:few|lot|bit|while|good)|good|nice|often|right|sure|simply)\\b)`, 'quite ' ],
		[ `(?<=\\b(?:for|chocolate|delicious|homemade|favourite|favorite|sweet) )desert(?! (?:island|sand|landscape|rose)s?\\b)|desert (?=(?:menu|wine|spoon|recipe|trolley)s?\\b)`, ( match ) => match.replace( /esert/i, 'essert' ) ],
		[ `(in|on|matter of|matters of) principal(?=[.,!;]|$| (?:we|and|but|I|this|it)\\b)`, '$1 principle' ],
		[ `principle (?=(?:reason|residence|aim|cause|investigator|designer|architect|engineer|contractor|concern)s?\\b)`, 'principal ' ],
		[ `complementary (?=(?:drink|breakfast|wi-?fi|parking|tea|coffee|delivery|glass|bottle|ticket|copy|consultation|upgrade|gift|toiletries)s?\\b)`, 'complimentary ' ],
		[ `(perfectly|beautifully|nicely) compliment(s|ed)?(?= (?:the|your|our|any|every)\\b)`, '$1 complement$2' ],
		[ `stationary (?=(?:shop|cupboard|supplies|order|set|paper|items)\\b)`, 'stationery ' ],
		[ `(walk|walked|drive|drove|go|went|run|ran|half|quarter|just) passed(?= (?:the|a|our|your|my|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|\\d+)\\b)`, '$1 past' ],
		[ `(in the) passed|(the) passed (?=(?:year|week|few|decade|month|century)s?\\b)`, ( match ) => match.replace( /passed/i, 'past' ) ],
		[ `past away`, 'passed away' ],
		[ `(?<=\\b(?:to|can't|cannot|couldn't|barely) )breath(?! (?:test|work)s?\\b)|(?<=^)breath (?=in\\b)`, ( match ) => match.replace( /breath/i, 'breathe' ) ],
		[ `(deep|a|out of|my) breathe`, '$1 breath' ],
		[ `bare (?=(?:in mind|with (?:us|me))\\b)`, 'bear ' ],
		[ `(lunch|coffee|tea|weekend|spring|city|summer|short|quick|well-earned|take a|have a|need a) brake(?! (?:pad|disc|fluid|light|check|service)s?\\b)`, '$1 break' ],
		[ `brake (?=(?:the (?:glass|ice|news|rules|law|habit|bank|mould|mold|silence|record|chain|cycle)|down\\b(?!hill)|even\\b))`, 'break ' ],
		[ `break (?=(?:pads|fluid|discs|lights)\\b)`, 'brake ' ],
		[ `(sneak|take a|have a|quick) peak(?= (?:at|inside|into|behind)\\b|[.!,]|$)`, '$1 peek' ],
		[ `(peaked|peeked|peaks) (?=(?:my|your|our|their|his|her) (?:interest|curiosity)\\b)`, ( match, word ) => ( /s$/i.test( word ) ? 'piques ' : 'piqued ' ) ],
		[ `piece of mind`, 'peace of mind' ],
		[ `peace of (?=(?:cake|paper|advice|furniture|art|work|equipment|land)\\b)`, 'piece of ' ],
		[ `(?<=\\b(?:want|like|need|order|able|where|how|ready|looking|easy|going) )to by(?= )(?! (?:the time|now)\\b)`, 'to buy' ],
		[ `(?<=^|[.,] )buy the way`, 'by the way' ],
		[ `(to|can|please|nice to|let's|will|come and) meat (?=(?:you|us|with|the team|up|our|your|at|new)\\b)`, '$1 meet ' ],
		[ `(for|on) sell(?=[.,!]|$| (?:in|at|by|now|from)\\b)`, '$1 sale' ],
		[ `(play|plays|played|playing) (an? (?:[a-zà-ÿ]+ )?)roll`, '$1 $2role' ],
		[ `(the|a) hole (?=(?:thing|team|family|day|week|time|world|process|experience|house|range|lot)\\b)`, '$1 whole ' ],
		[ `waist of (?=(?:time|money|space|energy|effort)\\b)|(?<=\\b(?:don't|not|never|to) )waist (?=(?:your|my|our|time|money|any)\\b)`, ( match ) => match.replace( /waist/i, 'waste' ) ],
		[ `(was|were|is|are|been|being) lead (?=by\\b)|(has|have|had) lead (?=(?:to|the)\\b)`, ( match ) => match.replace( /lead/i, 'led' ) ],
		[ `(?<=\\b(?:to|can|you'll|will|please|could|may|should|don't) )chose`, 'choose' ],
		[ `(?<=\\b(?:let us|let me|let you|let them|don't|didn't|to|I|we) )(?:no (?:if|that|what|whether)|now (?:if|what|how|whether))`, ( match ) => match.replace( /^now?/i, 'know' ) ],
		[ `(?<=\\b(?:I|he|she|we|they|you|never|always) )new (?=(?:that|how|what|it|about|exactly|where|this|from the)\\b)`, 'knew ' ],
		[ `(?<=\\b(?:come|click|right|live|work|over|stay|based|made|been|book|read more|look) )hear(?=[.,!]|$| (?:in|at|to|for|and|by|since)\\b)|${ START }hear (?=(?:at|in|are|is|you will|you'll)\\b)`, ( match ) => match.replace( /hear/i, 'here' ) ],
		[ `(?<=\\b(?:to|can|love to|you'll|we'd love to|will) )here (?=(?:from|about|what|your|you|the|more|it)\\b)(?!the (?:end|day)\\b)|(?<=\\bforward to )here`, ( match ) => match.replace( /here/i, 'hear' ) ],
		[ `(range|lots|variety|plenty|couple|kind|sort|instead|because|choice|selection) off (?=[a-zà-ÿ])`, '$1 of ' ],
		[ `(?<=\\b(?:visit|meet|join|contact|see|try|call|browse|view) )are (?=(?:[a-zà-ÿ]+ )?(?:team|shop|website|office|staff|store|showroom|gallery|products|services|menu|garden|blog)\\b)`, 'our ' ],
		[ `(?<=\\b(?:in|at|of|from|to|with|on) )are (?=(?:(?:new|own|latest|local|main) )?(?:shop|store|team|website|office|newsletter|showroom|range|customers|garden|workshop)\\b)`, 'our ' ],
		[ `(?<!\\ba )manger`, 'manager' ], [ `(?<!\\band )fro`, [ 'for', 'from' ] ], [ `pubic (?=(?:house|transport|holidays?|opinion|relations|sector|schools?|library|toilets?|speaking|liability)\\b)`, 'public ' ],
		[ `(away|far|comes|came|straight|apart|hear|heard) form`, '$1 from' ],
		[ `web ?(?:sight|cite)`, 'website' ],
		[ `on sight (?=(?:parking|cafe|restaurant|shop|team|support|staff)\\b)`, 'on-site ' ],
		[ `write (?=(?:here in|in the middle|away\\b|now\\b|next to))`, 'right ' ],
		[ `(?<=\\b(?:to|please|can|could) )right (?=(?:a (?!wrong)|an|your|to us|down)\\b)`, 'write ' ],
		[ `between you and I`, 'between you and me' ],
		[ `formally known as`, 'formerly known as' ],
		[ `everyday(?=[.!,]|$| (?:we|at|from|until|between|you|I|except)\\b)(?<!\\b(?:the|of|for|your|an|our|and|or) everyday)`, 'every day' ],
		[ `every day (?=(?:life|use|items|essentials|wear|objects|needs|low prices)\\b)`, 'everyday ' ],
		[ `(we|you|it|this|they|there|which|that) maybe (?=(?:able|used|available|required|subject|necessary|possible|changed|different|some|a|an|other|more)\\b)`, '$1 may be ' ],
		[ `${ START }may be (?=(?:we|you|they|I|it|he|she|the)\\b)`, 'maybe ' ],
	] },
	licence: { kind: 'words', variants: [ 'uk', 'au', 'in' ], find: [
		[ `(driving|the|a|your|our|under|full|premises|alcohol|software) license(?! (?:the|to|your|our|it|them)\\b)`, '$1 licence' ],
		[ `(to|can|will|we|I|they|and) practice (?=(?:your|yoga|the|law|medicine|mindfulness|what|regularly|every|speaking|in)\\b)(?!in)`, '$1 practise ' ],
	] },
	together: { kind: 'words', find: [
		[ 'alot', 'a lot' ], [ 'aswell', 'as well' ], [ 'infact', 'in fact' ], [ 'incase', 'in case' ], [ 'atleast', 'at least' ], [ 'no one\'s else', "no one else's" ], [ 'noone', 'no one' ], [ 'thankyou', 'thank you' ], [ 'apart of (?=(?:the|our|a|something|this|your|my)\\b)', 'a part of ' ],
		[ `(?:any|some|every) (?:thing|where|how)|every one (?=(?:is|was|knows|loves|has|can|will|who)\\b)|(?:any|some) one (?=(?:can|who|is|has|else|to)\\b)|no (?:where|thing)`, ( match ) => match.replace( / /, '' ) ],
		[ `(any|some|every|no) body (?=(?:is|was|knows|can|who|has|else|will|wants)\\b)`, '$1body ' ],
		[ `(my|him|her|it|our|them) sel(f|ves)(?![ -]?(?:catering|esteem|service|confidence))`, '$1sel$2' ],
		[ `(for) awhile`, '$1 a while' ],
		[ `an other`, 'another' ],
		[ `(?<=\\b(?:to|please|can|not|you|will) )(${ Object.keys( TWO_WORDS ).join( '|' ) }) (?=(?:your|the|a|an|to|and|for|here|with|up|our|in|on|online|now)\\b)(?<!\\b(?:prior|access|due|guide|introduction) to [a-zà-ÿ]+ )`, ( match, word ) => `${ TWO_WORDS[ word.toLowerCase() ] } ` ],
	] },
	phrase: { kind: 'words', find: [
		[ 'for all intensive purposes', 'for all intents and purposes' ], [ 'one in the same', 'one and the same' ], [ 'case and point', 'case in point' ], [ 'deep seeded', 'deep-seated' ],
		[ `tow the line`, 'toe the line' ], [ `(wet|wets|wetting) (?=(?:your|the|their|my) appetite\\b)`, ( match, word ) => word.toLowerCase().replace( 'wet', 'whet' ) + ' ' ], [ `nip (?:it|this|that) in the butt`, ( match ) => match.replace( /butt$/i, 'bud' ) ],
		[ `could care less`, "couldn't care less" ], [ `first come,? first serve(?!d)`, 'first come, first served' ], [ `(statue) of limitations`, 'statute of limitations' ], [ `escape goat`, 'scapegoat' ],
		[ `by in large`, 'by and large' ], [ `extract revenge`, 'exact revenge' ], [ `hunger pains`, 'hunger pangs' ], [ `mute point`, 'moot point' ], [ `slight of hand`, 'sleight of hand' ], [ `worse case scenario`, 'worst-case scenario' ],
		[ `in regards to`, [ 'in regard to', 'about' ] ], [ `with regards to`, [ 'with regard to', 'about' ] ], [ `(?:can|could) able to`, [ 'can', 'is able to' ] ], [ `discuss about`, 'discuss' ], [ `on accident`, 'by accident' ],
		[ `(since) (?=(?:two|three|four|five|six|ten|twenty|\\d{1,2}) (?:years|months|weeks|days)\\b(?! ago\\b))`, 'for ' ],
	] },
	i: { kind: 'punctuation', find: [
		[ `(?<=^\\s*|[a-zà-ÿ,;:!?“"(—-] ?)(?<!\\b(?:part|section|phase|type|step|roman|chapter|item) )i(?='(?:m|ve|ll|d)(?![a-zà-ÿ])|(?= (?!and ii\\b|or ii\\b|- |= ))\\s)`, 'I' ],
	] },
	month: { kind: 'punctuation', find: [
		[ `(?<=\\b(?:in|since|until|from|early|late|mid|by|last|next|every|this|end of|start of) )(march|may|august)(?= \\d|[.,]|$| (?:and|to|we|for|this|the)\\b)`, ( match, month ) => ( month === month.toLowerCase() && month !== 'may' || month === 'may' ? capital( month ) : null ) ],
		[ `(?<=\\b\\d{1,2}(?:st|nd|rd|th)?(?: of)? )(march|may|august)(?= \\d{4}|[.,]|$)`, ( match, month ) => ( month === month.toLowerCase() ? capital( month ) : null ) ],
	] },
	plural: { kind: 'punctuation', find: [
		[ `([a-zà-ÿ]{3,})'s (?=(?:are|were)\\b)(?<!\\b(?:who|what|that|it|there|here|where|he|she|how|people|men|women|children|else|one|body|today|(?:mine|yours|and) [a-zà-ÿ]+)'s )`, ( match, word ) => pluralOf( word, ' ' ) ],
		[ `(?<=\\b(?:many|several|these|those|various|numerous|fresh|our) )([a-zà-ÿ]{3,})'s(?=[.,!?;]|$| (?:and|in|for|with|at|from|to|are|we|on)\\b)`, ( match, word ) => pluralOf( word, '' ) ],
		[ `(photo|video|pizza|logo|menu|taco|avocado|tomato|potato|banana|panini|sofa|baby)'s(?=[.,!?;]|$| (?:and|in|for|with|at|from|to|of|on|&)\\b)`, ( match, word ) => pluralOf( word, '' ) ],
	] },
	wordy: { kind: 'style', find: Object.entries( {
		'in order to': 'to', 'due to the fact that': 'because', 'in spite of the fact that': 'although', 'despite the fact that': 'although', 'at this point in time': 'now', 'at the present time': 'now', 'at that point in time': 'then',
		'in the event that': 'if', 'for the purpose of': 'for', 'with the exception of': 'except', 'a large number of': 'many', 'a number of': [ 'several', 'some' ], 'the majority of': 'most', 'a majority of': 'most', 'in close proximity to': 'near',
		'in the near future': 'soon', 'on a regular basis': 'regularly', 'on a daily basis': 'daily', 'on a weekly basis': 'weekly', 'on a monthly basis': 'monthly', 'has the ability to': 'can', 'have the ability to': 'can', 'is able to': 'can', 'are able to': 'can',
		'make a decision': 'decide', 'take into consideration': 'consider', 'each and every': [ 'each', 'every' ], 'first and foremost': 'first', 'end result': 'result', 'final outcome': 'outcome', 'free gift': 'gift', 'past history': 'history',
		'advance planning': 'planning', 'completely unique': 'unique', 'very unique': 'unique', 'absolutely essential': 'essential', 'unexpected surprise': 'surprise', 'added bonus': 'bonus', 'close proximity': 'proximity', 'plan ahead': 'plan',
		'return back': 'return', 'repeat again': 'repeat', 'revert back': 'revert', 'reply back': 'reply', 'join together': 'join', 'combine together': 'combine', 'it is important to note that': '', 'please do not hesitate to': 'please', 'as a matter of fact': 'in fact',
		'until such time as': 'until', 'in terms of': [ 'in', 'for' ], 'whether or not': 'whether', 'the reason why': 'the reason', 'the reason is because': 'the reason is that', irregardless: 'regardless', utilise: 'use', utilize: 'use', utilising: 'using', utilizing: 'using', utilised: 'used', utilized: 'used',
		anyways: 'anyway', 'try and (?=(?:be|do|find|get|help|keep|make|see))': 'try to ', 'pin number': 'PIN', 'atm machine': 'ATM', 'as per': [ 'as in', 'following' ],
	} ) },
};

/** A word with the plural ending, when that is a word. */
function pluralOf( word, after ) {
	const form = [ `${ word }s`, `${ word }es` ].find( has );
	return form ? form + after : null;
}

/** Puts the parts of a match into a replacement text and keeps a capital letter at the start. */
function written( text, match ) {
	const filled = text.replace( /\$(\d)/g, ( all, number ) => match[ number ] || '' );
	const first = match[ 0 ][ 0 ];
	return filled && first !== first.toLowerCase() ? capital( filled ) : filled;
}

const compiled = new Map();

/** The patterns of a rule. A letter, a digit or a hyphen before or after them means that it is another word. */
function patterns( name ) {
	if ( ! compiled.has( name ) ) {
		compiled.set( name, RULES[ name ].find.map( ( [ source, replace ] ) => [ new RegExp( `(?<![a-zà-ÿ\\d'-])(?:${ source })(?!(?<=[a-zà-ÿ\\d])(?:[a-zà-ÿ\\d-]|'[a-zà-ÿ]))`, 'gi' ), replace ] ) );
	}
	return compiled.get( name );
}

/** Finds what one rule looks for. */
export function applyRule( name, text ) {
	return patterns( name ).flatMap( ( [ pattern, replace ] ) => [ ...text.matchAll( pattern ) ].flatMap( ( match ) => {
		const wanted = typeof replace === 'function' ? replace( ...match ) : replace;
		if ( wanted === null || wanted === undefined ) return [];
		// A space at the end only shows where the pattern stops.
		const space = match[ 0 ].endsWith( ' ' ) ? 1 : 0;
		const problem = match[ 0 ].slice( 0, match[ 0 ].length - space );
		const replacements = [ wanted ].flat().map( ( entry ) => written( entry, match ).trim() ).filter( ( entry ) => entry !== problem );
		return replacements.length ? [ { rule: `lfst-${ name }`, kind: RULES[ name ].kind, start: match.index, end: match.index + problem.length, replacements } ] : [];
	} ) );
}
