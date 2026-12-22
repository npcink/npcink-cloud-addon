( function () {
	'use strict';

	const config = window.npcinkCloudSiteKnowledge || {};
	const refreshController = document.querySelector( '[data-npcink-site-knowledge-refresh]' );
	if ( ! refreshController || ! config.ajaxUrl || ! config.action || ! config.nonce ) {
		return;
	}

	const initialState = refreshController.dataset.npcinkSiteKnowledgeState;
	if ( 'not_refreshed' !== initialState && 'stale' !== initialState ) {
		return;
	}

	const refresh = async () => {
		refreshController.setAttribute( 'aria-busy', 'true' );
		const body = new URLSearchParams( {
			action: config.action,
			nonce: config.nonce,
		} );

		try {
			const response = await window.fetch( config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
				},
				body: body.toString(),
			} );
			const payload = await response.json();

			if ( ! response.ok || ! payload.success || ! payload.data || ! payload.data.available ) {
				throw new Error();
			}

			// Reuse the escaped server renderer so counts, warnings and recovery
			// controls describe the same snapshot after an asynchronous refresh.
			const fragments = payload.data.status_fragments || {};
			const knowledge = document.querySelector( '.npcink-cloud-site-knowledge-summary' );
			const parsed = new DOMParser().parseFromString( fragments.knowledge || '', 'text/html' );
			const replacement = parsed.querySelector( '.npcink-cloud-site-knowledge-summary' );
			if ( ! knowledge || ! replacement ) {
				throw new Error();
			}
			if ( typeof window.npcinkCloudApplyStatusFragments === 'function' ) {
				window.npcinkCloudApplyStatusFragments( fragments );
			}
			const timeDetail = knowledge.querySelector( '.npcink-cloud-delivery-time' );
			const nextTimeDetail = replacement.querySelector( '.npcink-cloud-delivery-time' );
			const timeFocused = timeDetail && timeDetail.querySelector( 'summary' ) === document.activeElement;
			if ( timeDetail && nextTimeDetail ) {
				nextTimeDetail.open = timeDetail.open;
			}
			knowledge.replaceWith( replacement );
			if ( timeFocused && nextTimeDetail ) {
				nextTimeDetail.querySelector( 'summary' ).focus( { preventScroll: true } );
			}
			refreshController.dataset.npcinkSiteKnowledgeState = payload.data.state || 'fresh';
		} catch {
			// Never replace the last server-rendered status with transport diagnostics.
			refreshController.dataset.npcinkSiteKnowledgeState = 'unavailable';
		} finally {
			refreshController.setAttribute( 'aria-busy', 'false' );
		}
	};

	refresh();
}() );

// Reuse Core's existing authenticated heartbeat, without changing its frequency.
( function () {
	'use strict';
	if ( ! window.jQuery ) {
		return;
	}
	const active = () => document.querySelector( '[data-npcink-delivery]' );
	window.jQuery( document ).on( 'heartbeat-send.npcinkDelivery', ( event, data ) => {
		if ( ! document.hidden && active() ) {
			data.npcink_delivery = 1;
		}
	} ).on( 'heartbeat-tick.npcinkDelivery', ( event, data ) => {
		const next = data.npcink_delivery;
		const panel = active();
		if ( ! panel || ! next ) {
			return;
		}
		if ( ! next.label || next.finished ) {
			panel.removeAttribute( 'data-npcink-delivery' );
			if ( ! next.label ) {
				panel.remove();
				return;
			}
		}
		const label = panel.querySelector( 'strong' );
		const note = panel.querySelector( 'p' );
		if ( label.textContent !== next.label ) {
			label.textContent = next.label;
			panel.querySelector( 'span' ).textContent = next.percent + '%';
			const bar = panel.querySelector( 'progress' );
			bar.value = next.percent;
			bar.setAttribute( 'aria-label', next.label );
		}
		if ( note.textContent !== next.note ) {
			note.textContent = next.note;
		}
	} );
}() );
