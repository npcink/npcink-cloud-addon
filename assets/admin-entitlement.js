( function () {
	'use strict';

	const config = window.npcinkCloudEntitlement || {};
	const container = document.querySelector( '[data-npcink-entitlement-state]' );

	if ( ! container || ! config.ajaxUrl || ! config.action || ! config.nonce ) {
		return;
	}

	const summary = container.querySelector( '[data-npcink-entitlement-summary]' );
	const retry = container.querySelector( '[data-npcink-entitlement-retry]' );
	const spinner = container.querySelector( '.npcink-cloud-entitlement__spinner' );
	const metricRows = document.querySelectorAll( '[data-npcink-entitlement-metric]' );
	const usageFreshness = document.querySelector( '[data-npcink-usage-freshness]' );
	const connectionSummary = document.querySelector( '[data-npcink-connection-summary]' );
	const usagePendingLabel = usageFreshness ? usageFreshness.textContent : '';
	const initialState = container.dataset.npcinkEntitlementState || '';
	let retainedLabel = summary ? summary.textContent : '';
	let hasRetainedSummary = 'stale' === initialState && '' !== retainedLabel;
	let requestInFlight = false;

	if ( ! summary || ! retry ) {
		return;
	}

	const details = document.querySelector( '.npcink-cloud-usage-details' );
	const markRetainedUsage = () => {
		if ( details ) {
			details.open = true;
		}
		if ( usageFreshness && hasRetainedSummary ) {
			usageFreshness.textContent = config.usageFailedLabel || config.updateFailedLabel || 'Update failed';
			usageFreshness.hidden = false;
		} else if ( usageFreshness ) {
			usageFreshness.hidden = true;
		}
	};

	const setLoading = ( loading ) => {
		requestInFlight = loading;
		container.setAttribute( 'aria-busy', loading ? 'true' : 'false' );
		retry.disabled = loading;
		if ( spinner ) {
			spinner.classList.toggle( 'is-active', loading );
		}
	};

	const updateMetrics = ( metrics ) => {
		metricRows.forEach( ( row ) => {
			const key = row.dataset.npcinkEntitlementMetric || '';
			const metric = metrics && metrics[ key ] ? metrics[ key ] : {};
			const metricContainer = row.querySelector( '.npcink-cloud-entitlement-metric' );
			const label = row.querySelector( '[data-npcink-entitlement-metric-label]' );
			const valueLabel = row.querySelector( '[data-npcink-entitlement-metric-value]' );
			const statusLabel = row.querySelector( '[data-npcink-entitlement-metric-status]' );
			const progress = row.querySelector( '[data-npcink-entitlement-progress]' );

			row.hidden = ! metric.available;
			if ( details && 'usage' === key && row.hidden ) {
				details.open = true;
			}
			if ( metricContainer ) {
				metricContainer.title = metric.available && metric.tooltip ? metric.tooltip : '';
			}
			if ( label ) {
				label.textContent = metric.available && metric.label ? metric.label : '';
			}
			if ( valueLabel ) {
				valueLabel.textContent = metric.available ? ( metric.value_label || metric.label || '' ) : '';
			}
			if ( statusLabel ) {
				statusLabel.textContent = metric.available ? ( metric.status_label || '' ) : '';
				statusLabel.hidden = '' === statusLabel.textContent;
			}
			if ( progress ) {
				const hasPercent = null !== metric.percent && '' !== metric.percent && Number.isFinite( Number( metric.percent ) );
				progress.hidden = ! hasPercent;
				if ( hasPercent ) {
					const percent = Math.max( 0, Math.min( 100, Number( metric.percent ) ) );
					progress.style.setProperty( '--npcink-cloud-progress', percent + '%' );
					progress.setAttribute( 'aria-valuenow', String( percent ) );
				}
			}
		} );
	};

	const refresh = async ( mode ) => {
		if ( requestInFlight ) {
			return;
		}

		setLoading( true );
		if ( 'not_refreshed' === initialState ) {
			retry.hidden = true;
		}

		const body = new URLSearchParams( {
			action: config.action,
			nonce: config.nonce,
			mode,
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

			if ( ! response.ok || ! payload.success || ! payload.data || ! payload.data.label ) {
				const errorMessage = payload && payload.data && payload.data.message ? payload.data.message : '';
				const serverError = new Error( errorMessage || 'entitlement_refresh_failed' );
				serverError.fromServer = true;
				throw serverError;
			}

			summary.textContent = payload.data.label;
			retainedLabel = payload.data.label;
			hasRetainedSummary = true;
			container.dataset.npcinkEntitlementState = payload.data.state || container.dataset.npcinkEntitlementState;
			container.classList.remove( 'screen-reader-text' );
			container.classList.toggle( 'npcink-cloud-entitlement--attention', [ 'unavailable', 'refreshing', 'stale' ].includes( container.dataset.npcinkEntitlementState ) );
			if ( usageFreshness ) {
				usageFreshness.textContent = usagePendingLabel;
				usageFreshness.hidden = true;
			}
			retry.hidden = true;
			try {
				updateMetrics( payload.data.metrics || {} );
			} catch ( renderError ) {
				// A valid signed read remains successful if a replaced DOM node cannot
				// render its optional metrics.
				markRetainedUsage();
			}
			try {
				if ( typeof window.npcinkCloudApplyStatusFragments === 'function' ) {
					const fragments = payload.data.status_fragments || {};
					window.npcinkCloudApplyStatusFragments( fragments );
					if ( connectionSummary && typeof fragments.connection === 'string' ) {
						connectionSummary.hidden = false;
					}
				}
			} catch ( fragmentError ) {
				// Connection/service status stays as rendered server-side on initial load.
				markRetainedUsage();
			}
		} catch ( error ) {
			// Only server-provided messages are display-ready; a browser network
			// error text such as "Failed to fetch" must fall back to the
			// translated config labels below.
			const actionableMessage = error && error.fromServer && error.message && error.message !== config.failedLabel && 'entitlement_refresh_failed' !== error.message ? error.message : '';
			summary.textContent = hasRetainedSummary
				? retainedLabel + ( actionableMessage || ! usageFreshness ? ' · ' + ( actionableMessage || config.updateFailedLabel || 'Update failed' ) : '' )
				: ( actionableMessage || config.failedLabel || 'Plan and entitlement are temporarily unavailable.' );
			container.dataset.npcinkEntitlementState = 'unavailable';
			container.classList.add( 'npcink-cloud-entitlement--attention' );
			container.classList.remove( 'screen-reader-text' );
			retry.hidden = false;
			// A read failure has a narrower recovery than re-verifying the site.
			if ( connectionSummary ) {
				connectionSummary.hidden = true;
			}
			markRetainedUsage();
		} finally {
			setLoading( false );
			window.npcinkCloudSyncUsageRetry?.();
		}
	};

	retry.addEventListener( 'click', () => {
		const status = document.querySelector( '[data-npcink-site-knowledge-read-status]' );
		if ( status && status.hidden && status.textContent ) {
			document.querySelector( '[data-npcink-site-knowledge-status-retry]' )?.click();
		}
		return refresh( 'retry' );
	} );

	if ( [ 'not_refreshed', 'stale', 'refreshing' ].includes( initialState ) ) {
		refresh( 'auto' );
	}
}() );
