import { __ } from '@wordpress/i18n';

export const STATUSES = [
	{ value: '301', label: __( 'Moved permanently (301)', 'liteforge-site-tools' ) },
	{ value: '302', label: __( 'Moved for now (302)', 'liteforge-site-tools' ) },
	{ value: '308', label: __( 'Moved permanently, keep the request method (308)', 'liteforge-site-tools' ) },
	{ value: '307', label: __( 'Moved for now, keep the request method (307)', 'liteforge-site-tools' ) },
	{ value: '410', label: __( 'Gone, there is no new address (410)', 'liteforge-site-tools' ) },
];

export const KINDS = [
	{ value: 'exact', label: __( 'Exact address', 'liteforge-site-tools' ) },
	{ value: 'wildcard', label: __( 'Wildcard (*)', 'liteforge-site-tools' ) },
	{ value: 'regex', label: __( 'Pattern (advanced)', 'liteforge-site-tools' ) },
];

export const QUERIES = [
	{ value: 'ignore', label: __( 'Ignore: match with any parameters and drop them', 'liteforge-site-tools' ) },
	{ value: 'pass', label: __( 'Pass on: match with any parameters and add them to the new address', 'liteforge-site-tools' ) },
	{ value: 'require', label: __( 'Require: match only with the parameters in the old address', 'liteforge-site-tools' ) },
];

export const ORIGINS = {
	manual: __( 'Added by hand', 'liteforge-site-tools' ),
	auto: __( 'Address changed', 'liteforge-site-tools' ),
	import: __( 'Imported', 'liteforge-site-tools' ),
	setup: __( 'Theme setup', 'liteforge-site-tools' ),
};
