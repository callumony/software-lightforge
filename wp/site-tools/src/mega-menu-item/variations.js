import { __ } from '@wordpress/i18n';

const link = ( label ) => [ 'core/navigation-link', { label, url: '#', kind: 'custom' } ];
const heading = ( content ) => [ 'core/heading', { level: 3, content, fontSize: 'medium' } ];
const text = ( content ) => [ 'core/paragraph', { content, fontSize: 'small' } ];
const links = () => [ 'liteforge/mega-menu-links', {}, [ link( __( 'First link', 'liteforge-site-tools' ) ), link( __( 'Second link', 'liteforge-site-tools' ) ), link( __( 'Third link', 'liteforge-site-tools' ) ) ] ];
const group = ( blocks ) => [ 'core/group', { layout: { type: 'default' } }, blocks ];
const column = () => group( [ heading( __( 'Column heading', 'liteforge-site-tools' ) ), links() ] );
const feature = ( icon ) => group( [
	[ 'core/icon', { icon } ],
	heading( __( 'Feature name', 'liteforge-site-tools' ) ),
	text( __( 'One sentence about it.', 'liteforge-site-tools' ) ),
] );

export default [
	{
		name: 'columns',
		title: __( 'Mega menu: link columns', 'liteforge-site-tools' ),
		description: __( 'A panel with three columns of links.', 'liteforge-site-tools' ),
		icon: 'columns',
		isDefault: true,
		attributes: { mode: 'panel', panelWidth: 'container', columns: 3 },
		innerBlocks: [ column(), column(), column() ],
	},
	{
		name: 'dropdown',
		title: __( 'Dropdown menu', 'liteforge-site-tools' ),
		description: __( 'A narrow dropdown with one list of links.', 'liteforge-site-tools' ),
		icon: 'arrow-down-alt2',
		attributes: { mode: 'dropdown', columns: 1 },
		innerBlocks: [ links() ],
	},
	{
		name: 'featured',
		title: __( 'Mega menu: links and featured item', 'liteforge-site-tools' ),
		description: __( 'Two link columns beside an image, text and a button.', 'liteforge-site-tools' ),
		icon: 'align-pull-right',
		attributes: { mode: 'panel', panelWidth: 'wide', columns: 3 },
		innerBlocks: [
			column(),
			column(),
			group( [
				[ 'core/image', {} ],
				heading( __( 'Featured item', 'liteforge-site-tools' ) ),
				text( __( 'Say why it is worth a look.', 'liteforge-site-tools' ) ),
				[ 'core/buttons', {}, [ [ 'core/button', { text: __( 'Read more', 'liteforge-site-tools' ) } ] ] ],
			] ),
		],
	},
	{
		name: 'features',
		title: __( 'Mega menu: icon grid', 'liteforge-site-tools' ),
		description: __( 'Four cards with an icon, a heading and a line of text.', 'liteforge-site-tools' ),
		icon: 'grid-view',
		attributes: { mode: 'panel', panelWidth: 'wide', columns: 4 },
		innerBlocks: [ feature( 'core/star-filled' ), feature( 'core/people' ), feature( 'core/calendar' ), feature( 'core/envelope' ) ],
	},
].map( ( variation ) => ( {
	...variation,
	scope: [ 'inserter', 'transform' ],
	isActive: ( attributes, own ) => attributes.mode === own.mode && ( own.mode === 'dropdown' || ( attributes.panelWidth === own.panelWidth && attributes.columns === own.columns ) ),
} ) );
