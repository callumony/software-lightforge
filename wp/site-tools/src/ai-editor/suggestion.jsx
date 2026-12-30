import apiFetch from '@wordpress/api-fetch';
import { Button, Modal, Notice, RadioControl, Spinner, TextareaControl, TextControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { losesFormatting, plain, tidy } from './text';

const { provider } = window.lfstAi;

/** Text field that keeps bold, links and other simple formatting. Pasted text arrives without formatting. */
function RichField( { html, original, onChange } ) {
	const ref = useRef();
	useEffect( () => { ref.current.innerHTML = tidy( html, original ); }, [ html, original ] );
	const change = () => onChange( tidy( ref.current.innerHTML, original ) );
	const paste = ( e ) => {
		e.preventDefault();
		const selection = ref.current.ownerDocument.defaultView.getSelection();
		if ( ! selection.rangeCount || ! ref.current.contains( selection.anchorNode ) ) return;
		selection.deleteFromDocument();
		selection.getRangeAt( 0 ).insertNode( ref.current.ownerDocument.createTextNode( e.clipboardData.getData( 'text/plain' ).replace( /\s+/g, ' ' ) ) );
		selection.collapseToEnd();
		change();
	};
	return (
		<div>
			<div id="lfst-ai-field-label" className="lfst-ai-label">{ __( 'Suggestion', 'liteforge-site-tools' ) }</div>
			<div
				ref={ ref }
				className="lfst-ai-field"
				role="textbox"
				tabIndex={ 0 }
				aria-multiline="true"
				aria-labelledby="lfst-ai-field-label"
				aria-describedby="lfst-ai-field-help"
				contentEditable
				suppressContentEditableWarning
				onInput={ change }
				onPaste={ paste }
				onDrop={ ( e ) => e.preventDefault() }
				onClick={ ( e ) => { if ( e.target.closest( 'a' ) ) e.preventDefault(); } }
				onKeyDown={ ( e ) => { if ( e.key === 'Enter' && ! e.nativeEvent.isComposing ) e.preventDefault(); } }
			/>
			<p id="lfst-ai-field-help" className="description">{ __( 'You can edit it before you use it.', 'liteforge-site-tools' ) }</p>
		</div>
	);
}

/** Fields for the values that were suggested. */
function Fields( { request, result, values, setValues } ) {
	const set = ( name ) => ( value ) => setValues( { ...values, [ name ]: value } );
	const count = ( text, limit ) => sprintf( /* translators: 1: number of characters, 2: approximate limit. */ __( '%1$d of about %2$d characters. You can edit it before you use it.', 'liteforge-site-tools' ), [ ...text ].length, limit );
	switch ( request.task ) {
		case 'headline':
			return (
				<>
					{ result.suggestions.length > 1 && <RadioControl label={ __( 'Suggestions', 'liteforge-site-tools' ) } selected={ result.suggestions.includes( values.text ) ? values.text : '' } options={ result.suggestions.map( ( s ) => ( { value: s, label: s } ) ) } onChange={ set( 'text' ) } /> }
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Headline', 'liteforge-site-tools' ) } help={ __( 'You can edit it before you use it.', 'liteforge-site-tools' ) } value={ values.text } onChange={ set( 'text' ) } />
				</>
			);
		case 'seo':
			return (
				<>
					<TextControl __nextHasNoMarginBottom __next40pxDefaultSize label={ __( 'Search title', 'liteforge-site-tools' ) } help={ count( values.text, 60 ) } value={ values.text } onChange={ set( 'text' ) } />
					<TextareaControl __nextHasNoMarginBottom label={ __( 'Search description', 'liteforge-site-tools' ) } help={ count( values.description, 155 ) } value={ values.description } onChange={ set( 'description' ) } />
				</>
			);
		case 'alt':
			return <TextareaControl __nextHasNoMarginBottom label={ __( 'Image description', 'liteforge-site-tools' ) } help={ __( 'Check it against the image. You can edit it before you use it.', 'liteforge-site-tools' ) } value={ values.text } onChange={ set( 'text' ) } />;
		default:
			return <RichField html={ result.suggestions[ 0 ] } original={ request.text } onChange={ set( 'text' ) } />;
	}
}

/** Window that asks for one suggestion and lets the person use, edit or discard it. Nothing changes before that. */
export function Suggestion( { request, onClose } ) {
	const [ step, setStep ] = useState( request.task === 'alt' ? 'consent' : 'loading' );
	const [ attempt, setAttempt ] = useState( 0 );
	const [ result, setResult ] = useState( null );
	const [ values, setValues ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ stale, setStale ] = useState( false );
	const body = useRef();
	useEffect( () => {
		if ( step !== 'loading' ) return;
		const controller = new AbortController();
		const { task, post, text, title, tone, image } = request;
		apiFetch( { path: '/liteforge/v1/ai/suggest', method: 'POST', signal: controller.signal, data: { task, post, text, title, tone, image, consent: task === 'alt' } } ).then(
			( answer ) => {
				setResult( answer );
				setValues( { text: answer.suggestions[ 0 ], description: answer.description } );
				setStep( 'ready' );
			},
			( e ) => {
				if ( controller.signal.aborted ) return;
				setError( e.message );
				setStep( 'error' );
			}
		);
		return () => controller.abort();
	}, [ step, attempt, request ] );
	// The button that was pressed is gone after each step, so the focus would be lost.
	useEffect( () => { body.current?.focus(); }, [ step ] );
	const again = () => {
		setStale( false );
		setAttempt( attempt + 1 );
		setStep( 'loading' );
	};
	const accept = () => {
		if ( request.isUnchanged() ) {
			request.accept( values );
			onClose();
		} else {
			setStale( true );
		}
	};
	const isEmpty = values && ! plain( values.text ) && ! values.description;
	return (
		<Modal title={ request.label } onRequestClose={ onClose } shouldCloseOnClickOutside={ false } size="medium" className="lfst-ai-modal">
			<div ref={ body } tabIndex={ -1 } className="lfst-ai-body" data-step={ step }>
				{ step === 'consent' && (
					<>
						{ request.preview && <img src={ request.preview } alt="" className="lfst-ai-preview" /> }
						{ /* translators: %s: provider name. */ }
						<p>{ sprintf( __( 'To describe this image, this site sends it to %s. Do not send images of people who have not agreed to that, or images that must stay private.', 'liteforge-site-tools' ), provider ) }</p>
						<div className="lfst-ai-buttons">
							<Button __next40pxDefaultSize variant="primary" onClick={ () => setStep( 'loading' ) }>{ __( 'Send this image', 'liteforge-site-tools' ) }</Button>
							<Button __next40pxDefaultSize variant="tertiary" onClick={ onClose }>{ __( 'Do not send', 'liteforge-site-tools' ) }</Button>
						</div>
					</>
				) }
				{ step === 'loading' && (
					<>
						{ /* translators: %s: provider name. */ }
						<p role="status"><Spinner /> { sprintf( __( 'Waiting for an answer from %s. This can take a minute.', 'liteforge-site-tools' ), provider ) }</p>
						<div className="lfst-ai-buttons"><Button __next40pxDefaultSize variant="tertiary" onClick={ onClose }>{ __( 'Cancel', 'liteforge-site-tools' ) }</Button></div>
					</>
				) }
				{ step === 'error' && (
					<>
						<Notice status="error" isDismissible={ false }>{ error }</Notice>
						<div className="lfst-ai-buttons">
							<Button __next40pxDefaultSize variant="secondary" onClick={ again }>{ __( 'Try again', 'liteforge-site-tools' ) }</Button>
							<Button __next40pxDefaultSize variant="tertiary" onClick={ onClose }>{ __( 'Close', 'liteforge-site-tools' ) }</Button>
						</div>
					</>
				) }
				{ step === 'ready' && (
					<>
						{ [ 'improve', 'shorten', 'tone' ].includes( request.task ) && (
							<div>
								<div className="lfst-ai-label">{ __( 'Your text', 'liteforge-site-tools' ) }</div>
								<blockquote className="lfst-ai-original">{ plain( request.text ) }</blockquote>
							</div>
						) }
						<Fields request={ request } result={ result } values={ values } setValues={ setValues } />
						{ result.partial && <Notice status="info" isDismissible={ false }>{ __( 'This page is long, so only its beginning was used for the suggestion.', 'liteforge-site-tools' ) }</Notice> }
						{ [ 'improve', 'shorten', 'tone' ].includes( request.task ) && losesFormatting( request.text ) && <Notice status="warning" isDismissible={ false }>{ __( 'Your text has formatting that the suggestion does not keep, such as colours, footnotes or small images.', 'liteforge-site-tools' ) }</Notice> }
						{ stale && <Notice status="error" isDismissible={ false }>{ __( 'The original has changed since you asked, so the suggestion was not used. Copy what you need from it, or discard it and ask again.', 'liteforge-site-tools' ) }</Notice> }
						<p className="description">{ __( 'Suggestions can be wrong. Check names, numbers and facts.', 'liteforge-site-tools' ) }</p>
						<div className="lfst-ai-buttons">
							<Button __next40pxDefaultSize variant="primary" onClick={ accept } disabled={ isEmpty }>{ __( 'Use suggestion', 'liteforge-site-tools' ) }</Button>
							<Button __next40pxDefaultSize variant="secondary" onClick={ again }>{ __( 'Ask again', 'liteforge-site-tools' ) }</Button>
							<Button __next40pxDefaultSize variant="tertiary" onClick={ onClose }>{ __( 'Discard', 'liteforge-site-tools' ) }</Button>
						</div>
					</>
				) }
			</div>
		</Modal>
	);
}
