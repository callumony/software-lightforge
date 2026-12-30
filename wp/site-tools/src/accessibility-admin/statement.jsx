/* @jsxRuntime classic */
import { useEffect, useState } from '@wordpress/element';
import { Button, Notice, SelectControl, Spinner, TextareaControl, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { call } from './api.js';

const DONE = {
	created: __( 'The draft is ready. Read it, correct it and publish it yourself.', 'liteforge-site-tools' ),
	updated: __( 'The draft has the new text. Read it, correct it and publish it yourself.', 'liteforge-site-tools' ),
	beside: __( 'Somebody has changed the earlier draft, so it was left as it is. The new text is in a second draft. Keep the one you want and move the other to the trash.', 'liteforge-site-tools' ),
};

/** Links to a statement page. */
function Page( { page, label, isPublic } ) {
	return (
		<p>
			<strong>{ label }</strong> { page.title }{ ' ' }
			{ page.edit && <a href={ page.edit }>{ __( 'Edit', 'liteforge-site-tools' ) }<span className="screen-reader-text">: { label } { page.title }</span></a> }{ ' ' }
			<a href={ page.view }>{ isPublic ? __( 'View', 'liteforge-site-tools' ) : __( 'Preview', 'liteforge-site-tools' ) }<span className="screen-reader-text">: { label } { page.title }</span></a>
		</p>
	);
}

/** Questions for the statement, and the draft made from the answers. */
export function Statement() {
	const [ state, setState ] = useState( null );
	const [ answers, setAnswers ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ notice, setNotice ] = useState( null );
	useEffect( () => {
		let here = true;
		call( '/statement' ).then( ( found ) => {
			if ( ! here ) return;
			setState( found );
			setAnswers( found.answers );
		}, ( e ) => here && setNotice( { status: 'error', text: e.message } ) );
		return () => { here = false; };
	}, [] );
	const message = notice && <Notice status={ notice.status } onRemove={ () => setNotice( null ) }>{ notice.text }</Notice>;
	if ( ! state ) return message || <Spinner />;
	const save = async ( event ) => {
		event.preventDefault();
		setBusy( true );
		try {
			const found = await call( '/statement', answers );
			setState( found );
			setAnswers( found.answers );
			setNotice( { status: found.done === 'beside' ? 'warning' : 'success', text: DONE[ found.done ] } );
		} catch ( e ) {
			setNotice( { status: 'error', text: e.message } );
		}
		setBusy( false );
	};
	const field = ( key ) => ( { __nextHasNoMarginBottom: true, value: answers[ key ], onChange: ( value ) => setAnswers( { ...answers, [ key ]: value } ) } );
	return (
		<>
			<p>{ __( 'Writes a page that says what you aim for, what has been checked, which problems you know about and how visitors can reach you. It never says that the site meets a standard. Some laws ask for certain sentences, so have a lawyer read it if a law applies to you.', 'liteforge-site-tools' ) }</p>
			{ state.published && <Page page={ state.published } label={ __( 'Published page, which is never changed from here:', 'liteforge-site-tools' ) } isPublic /> }
			{ state.draft && <Page page={ state.draft } label={ __( 'Draft:', 'liteforge-site-tools' ) } /> }
			<form className="lfst-form" onSubmit={ save }>
				<TextControl __next40pxDefaultSize required label={ __( 'Organization or person behind the site', 'liteforge-site-tools' ) } maxLength={ 200 } { ...field( 'name' ) } />
				<SelectControl __next40pxDefaultSize label={ __( 'Standard you aim for', 'liteforge-site-tools' ) } help={ __( 'The newest one includes the older ones. Choose an older one only if a law or contract names it.', 'liteforge-site-tools' ) } options={ window.lfstAccessibility.standards } { ...field( 'standard' ) } />
				<TextControl __next40pxDefaultSize type="email" label={ __( 'Email address for reports', 'liteforge-site-tools' ) } help={ __( 'Fill in at least one of email, phone and address. They will be public.', 'liteforge-site-tools' ) } maxLength={ 200 } { ...field( 'email' ) } />
				<TextControl __next40pxDefaultSize type="tel" label={ __( 'Phone number', 'liteforge-site-tools' ) } maxLength={ 60 } { ...field( 'phone' ) } />
				<TextareaControl label={ __( 'Postal address', 'liteforge-site-tools' ) } maxLength={ 500 } rows={ 3 } { ...field( 'address' ) } />
				<TextControl __next40pxDefaultSize type="number" min={ 0 } max={ 90 } label={ __( 'Working days until you answer', 'liteforge-site-tools' ) } help={ __( 'Enter 0 to leave this out. Promise only what you can keep.', 'liteforge-site-tools' ) } { ...field( 'days' ) } onChange={ ( value ) => setAnswers( { ...answers, days: Number( value ) || 0 } ) } />
				<TextareaControl label={ __( 'What you do for accessibility (optional)', 'liteforge-site-tools' ) } help={ __( 'Only what is true today. Example: Our editors add captions to every new video.', 'liteforge-site-tools' ) } maxLength={ 3000 } rows={ 3 } { ...field( 'measures' ) } />
				<div>
					<h3>{ __( 'Known limits', 'liteforge-site-tools' ) }</h3>
					{ state.limits.length > 0
						? <><p>{ __( 'These come from your results and are added by themselves:', 'liteforge-site-tools' ) }</p><ul className="lfst-a11y-limits">{ state.limits.map( ( limit ) => <li key={ limit }>{ limit }</li> ) }</ul></>
						: <p>{ __( 'Your results have no open problems on record. If you have not checked the pages yet, do that first.', 'liteforge-site-tools' ) }</p> }
				</div>
				<TextareaControl label={ __( 'Other limits you know about (optional)', 'liteforge-site-tools' ) } help={ __( 'One per line. Say what does not work and, if there is one, the other way to get it.', 'liteforge-site-tools' ) } maxLength={ 5000 } rows={ 4 } { ...field( 'limits' ) } />
				<Button variant="primary" type="submit" isBusy={ busy } disabled={ busy }>{ state.draft && ! state.draft.changed ? __( 'Save and update the draft', 'liteforge-site-tools' ) : __( 'Save and make a draft', 'liteforge-site-tools' ) }</Button>
			</form>
			{ message }
		</>
	);
}
