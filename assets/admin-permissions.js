( function() {
	'use strict';

	var config = window.npcinkCloudPermissions || {};
	var forms = document.querySelectorAll( '[data-npcink-local-permission]' );

	forms.forEach( function( form ) {
		var checkbox = form.querySelector( '.npcink-ai-switch__input' );
		var hiddenValue = form.querySelector( '[data-npcink-local-permission-value]' );
		var progress = form.querySelector( '[data-npcink-local-permission-progress]' );

		if ( ! checkbox || ! hiddenValue ) {
			return;
		}

		var autosaveHint = form.querySelector( '[data-npcink-autosave-hint]' );
		if ( autosaveHint ) { autosaveHint.hidden = false; }

		checkbox.addEventListener( 'change', function() {
			hiddenValue.value = checkbox.checked ? '1' : '0';
			checkbox.removeAttribute( 'name' );
			checkbox.disabled = true;
			form.classList.add( 'is-saving' );
			form.setAttribute( 'aria-busy', 'true' );

			if ( progress ) {
				progress.hidden = false;
				// English literal is a last-resort fallback for a broken server
				// injection; normal rendering always uses config.savingLabel.
				progress.textContent = config.savingLabel || 'Saving…';
			}

			form.submit();
		} );
	} );

	var focusForm = document.querySelector( '[data-npcink-local-permission-focus]' );
	if ( focusForm ) {
		var feedback = focusForm.querySelector( '[data-npcink-local-permission-feedback]' );
		var control = focusForm.querySelector( '.npcink-ai-switch__input' );
		var focusTarget = feedback || control;

		if ( focusTarget ) {
			focusTarget.focus( { preventScroll: true } );
			focusTarget.scrollIntoView( { block: 'center', behavior: 'smooth' } );
		}
	}

	// Only the local recovery POST gets a copy of the address. The browser
	// authorization form never owns the recovery code or its nonce.
	var recovery = document.querySelector( '#npcink-cloud-recovery' );
	var address = document.querySelector( '#npcink-cloud-base-url' );
	if ( recovery && address ) {
		recovery.addEventListener( 'submit', function( event ) {
			if ( ! address.reportValidity() ) {
				event.preventDefault();
				return;
			}
			recovery.elements.base_url.value = address.value;
		} );
		recovery.querySelector( 'button' ).disabled = false;
	}
}() );
