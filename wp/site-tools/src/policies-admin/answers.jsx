/* @jsxRuntime classic */
import { Button, CheckboxControl, SelectControl, TextareaControl, TextControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';

const field = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };

/** Whether an answer has a value. */
const isAnswered = ( answer ) => !! answer && ! answer.unknown && answer.value.length > 0;

/** The control that fits the type of a question. */
function Control( { question, value, disabled, onChange } ) {
	const { type, label, help, options, range } = question;
	const props = { label, help: help || undefined, disabled };
	if ( type === 'choice' ) {
		return <SelectControl { ...field } { ...props } value={ value } options={ [ { value: '', label: __( 'Choose', 'liteforge-site-tools' ) }, ...options ] } onChange={ onChange } />;
	}
	if ( type === 'many' ) {
		const list = Array.isArray( value ) ? value : [];
		const toggle = ( option, on ) => {
			if ( option === 'none' ) onChange( on ? [ 'none' ] : [] );
			else onChange( on ? [ ...list.filter( ( one ) => one !== 'none' ), option ] : list.filter( ( one ) => one !== option ) );
		};
		return (
			<fieldset className="lfst-field" disabled={ disabled }>
				<legend>{ label }</legend>
				{ help && <p className="description">{ help }</p> }
				{ options.map( ( option ) => <CheckboxControl __nextHasNoMarginBottom key={ option.value } label={ option.label } disabled={ disabled } checked={ list.includes( option.value ) } onChange={ ( on ) => toggle( option.value, on ) } /> ) }
			</fieldset>
		);
	}
	if ( type === 'long' ) return <TextareaControl __nextHasNoMarginBottom { ...props } rows={ 3 } maxLength={ 2000 } value={ value } onChange={ onChange } />;
	if ( type === 'number' ) return <TextControl { ...field } { ...props } type="number" min={ range[ 0 ] } max={ range[ 1 ] } value={ value } onChange={ onChange } />;
	return <TextControl { ...field } { ...props } maxLength={ 300 } value={ value } onChange={ onChange } />;
}

/** The questionnaire. */
export function Answers( { state, run, busy, edits, setEdits } ) {
	const current = ( id ) => ( id in edits ? edits[ id ] : state.questions.find( ( question ) => question.id === id ).answer );
	const shown = state.questions.filter( ( { when } ) => ! when || ( isAnswered( current( when[ 0 ] ) ) && current( when[ 0 ] ).value === when[ 1 ] ) );
	const open = shown.filter( ( { id } ) => ! isAnswered( current( id ) ) );
	const set = ( id, answer ) => setEdits( { ...edits, [ id ]: answer } );
	const save = async ( event ) => {
		event.preventDefault();
		if ( await run( '/answers', { answers: edits } ) ) setEdits( {} );
	};
	return (
		<form className="lfst-policies-form" onSubmit={ save }>
			<p role="status">
				{ open.length
					? sprintf( /* translators: 1: number of questions without an answer, 2: number of questions. */ __( 'Open: %1$d of %2$d questions. You can make a draft at any time. Open questions are marked in it.', 'liteforge-site-tools' ), open.length, shown.length )
					: __( 'All questions are answered.', 'liteforge-site-tools' ) }
			</p>
			{ Object.entries( state.groups ).map( ( [ group, title ] ) => (
				<section key={ group } aria-label={ title }>
					<h2>{ title }</h2>
					{ shown.filter( ( question ) => question.group === group ).map( ( question ) => {
						const { id, type, label } = question;
						const answer = current( id );
						const empty = type === 'many' ? [] : '';
						return (
							<div className={ isAnswered( answer ) ? 'lfst-policies-question' : 'lfst-policies-question is-open' } key={ id }>
								<Control question={ question } value={ answer && ! answer.unknown ? answer.value : empty } disabled={ !! answer?.unknown } onChange={ ( value ) => set( id, value.length ? { unknown: false, value } : null ) } />
								<CheckboxControl
									__nextHasNoMarginBottom
									label={ <>{ __( 'I do not know yet', 'liteforge-site-tools' ) }<span className="screen-reader-text">: { label }</span></> }
									checked={ !! answer?.unknown }
									onChange={ ( on ) => set( id, on ? { unknown: true, value: empty } : null ) }
								/>
								{ ! isAnswered( answer ) && <span className="lfst-policies-badge">{ __( 'Open', 'liteforge-site-tools' ) }</span> }
							</div>
						);
					} ) }
				</section>
			) ) }
			<Button variant="primary" type="submit" isBusy={ busy } disabled={ busy || ! Object.keys( edits ).length }>{ __( 'Save answers', 'liteforge-site-tools' ) }</Button>
		</form>
	);
}
