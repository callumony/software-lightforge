/* @jsxRuntime classic */
import { registerPlugin } from '@wordpress/plugins';
import { PluginDocumentSettingPanel, store as editorStore } from '@wordpress/editor';
import { MediaUpload, MediaUploadCheck } from '@wordpress/block-editor';
import { Button, CheckboxControl, Notice, TextareaControl, TextControl } from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { useMemo } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import './index.css';

const data = window.lfstSeo;
const TITLE_LENGTH = 60;
const DESCRIPTION_LENGTH = 160;

const clean = ( text ) => text.replace( /\s+/g, ' ' ).trim();

function plainText( html ) {
	const doc = new window.DOMParser().parseFromString( html, 'text/html' );
	doc.querySelectorAll( 'script,style' ).forEach( ( el ) => el.remove() );
	return clean( doc.body.textContent );
}

// Mirrors Document::excerpt() in PHP.
function summarize( excerpt, content ) {
	if ( excerpt.trim() ) return plainText( excerpt );
	const paragraphs = content.match( /<p\b[^>]*>[\s\S]*?<\/p>/gi );
	const text = ( paragraphs && plainText( paragraphs.join( ' ' ) ) ) || plainText( content.replace( /</g, ' <' ) );
	return text.length <= DESCRIPTION_LENGTH ? text : text.slice( 0, DESCRIPTION_LENGTH ).replace( /\s+\S*$/, '' ).replace( /[ ,;:]+$/, '' ) + '…';
}

// Mirrors Document::render() in PHP.
function render( template, values ) {
	return template.split( '%sep%' )
		.map( ( part ) => clean( part.replace( /%([a-z_]+)%/g, ( all, key ) => values[ key ] ?? all ) ) )
		.filter( Boolean )
		.join( ` ${ data.separator } ` );
}

function lengthHelp( text, limit, isDefault ) {
	const count = [ ...text ].length;
	const base = count > limit
		/* translators: 1: number of characters, 2: approximate limit. */
		? sprintf( __( '%1$d characters. Search engines usually cut this off after about %2$d.', 'liteforge-site-tools' ), count, limit )
		/* translators: 1: number of characters, 2: approximate limit. */
		: sprintf( __( '%1$d of about %2$d characters.', 'liteforge-site-tools' ), count, limit );
	return isDefault ? `${ __( 'Using the default.', 'liteforge-site-tools' ) } ${ base }` : base;
}

function isAddress( value ) {
	if ( value.startsWith( '/' ) && ! value.startsWith( '//' ) ) return true;
	try {
		return [ 'http:', 'https:' ].includes( new URL( value ).protocol );
	} catch {
		return false;
	}
}

function OwnerNotice( { outputs } ) {
	const names = [ ...new Set( Object.values( outputs ).filter( ( o ) => ! o.owned && o.provider ).map( ( o ) => o.provider ) ) ];
	const off = Object.values( outputs ).some( ( o ) => ! o.owned && ! o.provider );
	if ( ! names.length && ! off ) return null;
	return (
		<Notice status="warning" isDismissible={ false }>
			{ names.length
				/* translators: %s: plugin name. */
				? sprintf( __( '%s is active and prints some or all of these tags, so changes here may have no effect. Edit them there, or choose Always for each tag in the SEO and Social sharing settings.', 'liteforge-site-tools' ), names.join( ', ' ) )
				: __( 'Some of these tags are turned off in the SEO and Social sharing settings, so changes here may have no effect.', 'liteforge-site-tools' ) }
		</Notice>
	);
}

function SeoPanels() {
	const { type, id, title, excerpt, content, link, meta, featured, hasPassword } = useSelect( ( select ) => {
		const { getCurrentPostType, getCurrentPostId, getEditedPostAttribute, getCurrentPostAttribute, getPermalink } = select( editorStore );
		return {
			type: getCurrentPostType(),
			id: getCurrentPostId(),
			title: getEditedPostAttribute( 'title' ) || '',
			excerpt: getEditedPostAttribute( 'excerpt' ) || '',
			content: getCurrentPostAttribute( 'content' ) || '',
			link: getPermalink() || '',
			meta: getEditedPostAttribute( 'meta' ),
			featured: getEditedPostAttribute( 'featured_media' ) || 0,
			hasPassword: !! getEditedPostAttribute( 'password' ),
		};
	}, [] );
	const template = Number( id ) === data.frontPage && data.frontPage ? { ...data.templates[ type ], ...data.home } : data.templates[ type ];
	const imageId = meta?.lfst_seo_social_image_id || 0;
	const image = useSelect( ( select ) => {
		const wanted = imageId || featured;
		return wanted ? select( coreStore ).getEntityRecord( 'postType', 'attachment', wanted, { context: 'view' } ) : null;
	}, [ imageId, featured ] );
	const { editPost } = useDispatch( editorStore );
	const summary = useMemo( () => ( hasPassword ? '' : summarize( excerpt, content ) ), [ excerpt, content, hasPassword ] );

	if ( ! template || ! meta || ! ( 'lfst_seo_title' in meta ) ) return null;

	const get = ( key ) => meta[ `lfst_seo_${ key }` ];
	const set = ( key ) => ( value ) => editPost( { meta: { [ `lfst_seo_${ key }` ]: value } } );
	const pageTitle = plainText( title );
	const values = { title: pageTitle, sitename: data.siteName, tagline: data.tagline, excerpt: summary, page: '', search: '' };
	const defaultTitle = render( template.title, values );
	const defaultDescription = render( template.description, values );
	const seoTitle = get( 'title' ) || defaultTitle;
	const seoDescription = get( 'description' ) || defaultDescription;
	const canonical = get( 'canonical' );
	const hidden = get( 'noindex' ) || data.templates[ type ].noindex;

	const social = data.social;
	const defaultSocialTitle = get( 'title' ) || clean( `${ pageTitle } ${ social?.suffix || '' }` );
	const defaultSocialDescription = seoDescription || social?.description || '';
	const imageUrl = image?.source_url || social?.image;

	return (
		<>
			<PluginDocumentSettingPanel name="lfst-seo" title={ __( 'Search appearance', 'liteforge-site-tools' ) } className="lfst-seo-panel">
				<div className="lfst-seo-fields">
					<OwnerNotice outputs={ data.outputs } />
					{ data.hidden && (
						<Notice status="info" isDismissible={ false }>
							{ data.hidden === 'environment'
								? __( 'This is not the live site, so search engines are asked not to index any page. The live site is not affected.', 'liteforge-site-tools' )
								: __( 'Search engines are asked not to index this site. Change this in Settings, Reading.', 'liteforge-site-tools' ) }
						</Notice>
					) }
					<div className="lfst-preview" role="group" aria-label={ __( 'Search result preview', 'liteforge-site-tools' ) }>
						{ hidden ? <p>{ __( 'This page is set to stay out of search results.', 'liteforge-site-tools' ) }</p> : (
							<>
								<p className="lfst-preview__url">{ canonical && isAddress( canonical ) ? canonical : link }</p>
								<p className="lfst-preview__title">{ seoTitle }</p>
								<p className="lfst-preview__text">{ seoDescription || __( 'No description. Search engines will pick text from the page.', 'liteforge-site-tools' ) }</p>
							</>
						) }
					</div>
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Title', 'liteforge-site-tools' ) } placeholder={ defaultTitle } help={ lengthHelp( seoTitle, TITLE_LENGTH, ! get( 'title' ) ) } value={ get( 'title' ) } onChange={ set( 'title' ) } />
					<TextareaControl __nextHasNoMarginBottom label={ __( 'Description', 'liteforge-site-tools' ) } placeholder={ defaultDescription } help={ lengthHelp( seoDescription, DESCRIPTION_LENGTH, ! get( 'description' ) ) } value={ get( 'description' ) } onChange={ set( 'description' ) } />
					<div>
						<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="url" label={ __( 'Canonical address', 'liteforge-site-tools' ) } help={ __( 'Only needed when the same content has another main address.', 'liteforge-site-tools' ) } value={ canonical } onChange={ set( 'canonical' ) } />
						{ canonical && ! isAddress( canonical ) && <p className="lfst-seo-fields__error" role="alert">{ __( 'Enter a full address that starts with https://. Other values are not saved.', 'liteforge-site-tools' ) }</p> }
					</div>
					<CheckboxControl __nextHasNoMarginBottom label={ __( 'Keep out of search results (noindex)', 'liteforge-site-tools' ) } help={ __( 'Also removes the page from the sitemap.', 'liteforge-site-tools' ) } checked={ get( 'noindex' ) } onChange={ set( 'noindex' ) } />
					<CheckboxControl __nextHasNoMarginBottom label={ __( 'Do not follow links on this page (nofollow)', 'liteforge-site-tools' ) } checked={ get( 'nofollow' ) } onChange={ set( 'nofollow' ) } />
				</div>
			</PluginDocumentSettingPanel>
			{ social && (
				<PluginDocumentSettingPanel name="lfst-social" title={ __( 'Social sharing', 'liteforge-site-tools' ) } className="lfst-social-panel">
					<div className="lfst-seo-fields">
						<OwnerNotice outputs={ social.outputs } />
						<div className="lfst-preview lfst-preview--social" role="group" aria-label={ __( 'Social preview', 'liteforge-site-tools' ) }>
							{ imageUrl && <img src={ imageUrl } alt="" /> }
							<div>
								<p className="lfst-preview__url">{ data.host }</p>
								<p className="lfst-preview__title">{ get( 'social_title' ) || defaultSocialTitle }</p>
								<p className="lfst-preview__text">{ get( 'social_description' ) || defaultSocialDescription }</p>
							</div>
						</div>
						<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Social title', 'liteforge-site-tools' ) } placeholder={ defaultSocialTitle } value={ get( 'social_title' ) } onChange={ set( 'social_title' ) } />
						<TextareaControl __nextHasNoMarginBottom label={ __( 'Social description', 'liteforge-site-tools' ) } placeholder={ defaultSocialDescription } value={ get( 'social_description' ) } onChange={ set( 'social_description' ) } />
						<MediaUploadCheck fallback={ <p>{ __( 'You do not have permission to choose images.', 'liteforge-site-tools' ) }</p> }>
							<MediaUpload
								title={ __( 'Choose a social image', 'liteforge-site-tools' ) }
								allowedTypes={ [ 'image' ] }
								value={ imageId }
								onSelect={ ( media ) => set( 'social_image_id' )( media.id ) }
								render={ ( { open } ) => <Button variant="secondary" __next40pxDefaultSize onClick={ open }>{ imageId ? __( 'Replace social image', 'liteforge-site-tools' ) : __( 'Choose social image', 'liteforge-site-tools' ) }</Button> }
							/>
						</MediaUploadCheck>
						{ !! imageId && <Button variant="tertiary" isDestructive onClick={ () => set( 'social_image_id' )( 0 ) }>{ __( 'Remove social image', 'liteforge-site-tools' ) }</Button> }
						<p className="description">{ __( 'Best size: 1200 by 630 pixels. Without a social image, the featured image or the site default is used.', 'liteforge-site-tools' ) }</p>
					</div>
				</PluginDocumentSettingPanel>
			) }
		</>
	);
}

registerPlugin( 'lfst-seo', { render: SeoPanels } );
