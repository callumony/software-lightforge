/* @jsxRuntime classic */
import { Button, CheckboxControl, Notice, TextControl } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

const { today, user } = window.lfstPolicies;

/** Says how far a policy is. */
function Status( { review } ) {
	const text = {
		none: __( 'No draft yet', 'liteforge-site-tools' ),
		draft: __( 'Not reviewed', 'liteforge-site-tools' ),
		reviewed: sprintf( /* translators: 1: name of a person, 2: date. */ __( 'Reviewed by %1$s on %2$s', 'liteforge-site-tools' ), review.name, review.date ),
		look: __( 'Needs a look', 'liteforge-site-tools' ),
	};
	return (
		<>
			<p className={ `lfst-policies-status is-${ review.status }` }>{ text[ review.status ] }</p>
			{ review.reasons.length > 0 && <p>{ review.reasons.join( ' ' ) } { sprintf( /* translators: 1: name of a person, 2: date. */ __( 'The last review was by %1$s on %2$s.', 'liteforge-site-tools' ), review.name, review.date ) }</p> }
		</>
	);
}

/** Describes a page and links to it. */
function Page( { page, label, latest } ) {
	return (
		<div className="lfst-policies-page">
			<p><strong>{ label }</strong> { page.title } ({ page.status }) <a href={ page.edit }>{ __( 'Edit', 'liteforge-site-tools' ) }<span className="screen-reader-text"> { page.title }</span></a> <a href={ page.view }>{ page.public ? __( 'View', 'liteforge-site-tools' ) : __( 'Preview', 'liteforge-site-tools' ) }<span className="screen-reader-text"> { page.title }</span></a></p>
			{ page.number !== latest && <p>{ sprintf( /* translators: 1: version number, 2: version number. */ __( 'Its text comes from version %1$d. The newest is version %2$d.', 'liteforge-site-tools' ), page.number, latest ) }</p> }
			{ page.edited.length > 0 && <p>{ sprintf( /* translators: %s: headings. */ __( 'Changed by you, so new drafts leave these parts alone: %s. Compare the newest version with the page under “Versions” to see what differs.', 'liteforge-site-tools' ), page.edited.join( ', ' ) ) }</p> }
			{ page.public && page.note && <Notice status="warning" isDismissible={ false }>{ __( 'Visitors can see the review note at the start of this page. Edit the page and delete that part.', 'liteforge-site-tools' ) }</Notice> }
		</div>
	);
}

/** Form to confirm that somebody has read the text. */
function ReviewForm( { policy, run, busy } ) {
	const [ name, setName ] = useState( user );
	const [ date, setDate ] = useState( today );
	const [ confirmed, setConfirmed ] = useState( false );
	const save = async ( event ) => {
		event.preventDefault();
		if ( await run( '/review', { policy: policy.id, name, date, confirmed } ) ) setConfirmed( false );
	};
	return (
		<details>
			<summary>{ __( 'Confirm a review', 'liteforge-site-tools' ) }<span className="screen-reader-text">: { policy.title }</span></summary>
			<form className="lfst-policies-form" onSubmit={ save }>
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Name of the person who read it', 'liteforge-site-tools' ) } maxLength={ 200 } value={ name } onChange={ setName } />
				<TextControl __nextHasNoMarginBottom __next40pxDefaultSize type="date" max={ today } label={ __( 'Date', 'liteforge-site-tools' ) } value={ date } onChange={ setDate } />
				<CheckboxControl __nextHasNoMarginBottom label={ __( 'I have read the whole text and it is right for this site', 'liteforge-site-tools' ) } checked={ confirmed } onChange={ setConfirmed } />
				<Button variant="secondary" type="submit" disabled={ busy }>{ __( 'Confirm the review', 'liteforge-site-tools' ) }</Button>
			</form>
		</details>
	);
}

/** Chooses the page WordPress links to as the privacy policy. */
function PrivacyPage( { state, policy, run, busy } ) {
	const current = state.privacyPage;
	const own = policy.live || policy.page;
	if ( ! state.canSetPage || ! own ) return null;
	if ( current?.id === own.id ) return <p>{ __( 'WordPress uses this page as the privacy page of the site.', 'liteforge-site-tools' ) }</p>;
	return (
		<div className="lfst-policies-row">
			<span>
				{ current
					? sprintf( /* translators: 1: title of a page, 2: its status. */ __( 'WordPress now uses “%1$s” (%2$s) as the privacy page.', 'liteforge-site-tools' ), current.title, current.status )
					: __( 'WordPress has no privacy page set.', 'liteforge-site-tools' ) }
			</span>
			<Button variant="secondary" disabled={ busy } onClick={ () => run( '/privacy-page', {} ) }>{ __( 'Use this page as the privacy page', 'liteforge-site-tools' ) }</Button>
		</div>
	);
}

/** One policy: its state, its pages and what can be done with it. */
function Policy( { state, policy, run, busy } ) {
	const { version, page, live, open } = policy;
	const latest = version?.number;
	const isNew = version && ( page ? page.number !== latest : ! live || live.number !== latest );
	return (
		<li>
			<h2>{ policy.title }</h2>
			<Status review={ policy.review } />
			{ version && <p>{ sprintf( /* translators: 1: version number, 2: date, 3: name of a person. */ __( 'Newest draft: version %1$d, made on %2$s by %3$s.', 'liteforge-site-tools' ), latest, version.date, version.author ) }</p> }
			{ open > 0 && <p>{ sprintf( /* translators: %d: number of open items. */ _n( 'The text has %d open item to fill in.', 'The text has %d open items to fill in.', open, 'liteforge-site-tools' ), open ) }</p> }
			{ live && <Page page={ live } latest={ latest } label={ __( 'Page on the site:', 'liteforge-site-tools' ) } /> }
			{ page && <Page page={ page } latest={ latest } label={ __( 'Unpublished page:', 'liteforge-site-tools' ) } /> }
			{ live && ( page || isNew ) && <p>{ __( 'The page on the site is never changed for you. The new text goes to an unpublished page, together with the parts you had edited. When it is right, publish it and move the old page to the trash. Links to the old address then need the new one.', 'liteforge-site-tools' ) }</p> }
			{ version && (
				<div className="lfst-policies-row">
					{ isNew && <Button variant="primary" disabled={ busy } onClick={ () => run( '/page', { policy: policy.id } ) }>{ page ? __( 'Put the new draft on the unpublished page', 'liteforge-site-tools' ) : __( 'Create an unpublished page', 'liteforge-site-tools' ) }<span className="screen-reader-text">: { policy.title }</span></Button> }
					<Button variant="secondary" href={ policy.download }>{ sprintf( /* translators: %s: file name. */ __( 'Download %s', 'liteforge-site-tools' ), policy.file ) }</Button>
				</div>
			) }
			{ policy.id === 'privacy' && <PrivacyPage state={ state } policy={ policy } run={ run } busy={ busy } /> }
			{ version && <ReviewForm policy={ policy } run={ run } busy={ busy } /> }
		</li>
	);
}

/** The three policies. */
export function Drafts( props ) {
	const { state, run, busy } = props;
	const unsettled = state.conflicts.some( ( conflict ) => ! conflict.settled );
	return (
		<>
			<p>{ __( 'Drafts use your saved answers and what the site does now. Each one is kept as a version. Downloads have the text of your page if there is one, with your edits.', 'liteforge-site-tools' ) }</p>
			{ unsettled && <Notice status="warning" isDismissible={ false }>{ __( 'Some answers do not match the site. Look under “Differences” first, or the drafts will list them as not settled.', 'liteforge-site-tools' ) }</Notice> }
			<Button variant="primary" isBusy={ busy } disabled={ busy } onClick={ () => run( '/drafts', {} ) }>{ state.versions.length ? __( 'Make new drafts', 'liteforge-site-tools' ) : __( 'Make the first drafts', 'liteforge-site-tools' ) }</Button>
			<ul className="lfst-policies-cards">{ state.policies.map( ( policy ) => <Policy key={ policy.id } { ...props } policy={ policy } /> ) }</ul>
		</>
	);
}
