( function ( $ ) {
	'use strict';

	$( function () {
		const modal = $( '#kaspa-payment-popup' );
		if ( ! modal.length ) {
			return;
		}
		// A transformed theme wrapper can make a fixed child position against
		// that wrapper instead of the browser viewport.
		modal.appendTo( document.body );

		const qrImage = modal.find( '.kaspa-payment-qr img[data-kaspabuy-uri]' )[ 0 ];
		if ( qrImage ) {
			try {
				// WooCommerce's bundled jQuery QR encoder draws directly into a local canvas.
				const canvas = $( '<div>' ).qrcode( {
					text: qrImage.dataset.kaspabuyUri,
					correctLevel: 0, // Medium error correction.
					width: 512,
					height: 512
				} ).find( 'canvas' )[ 0 ];
				canvas.setAttribute( 'role', 'img' );
				canvas.setAttribute( 'aria-label', qrImage.alt );
				qrImage.replaceWith( canvas );
			} catch ( error ) {
				// Missing encoder or canvas support must not prevent copying or checking payment.
				$( qrImage ).closest( '.kaspa-payment-qr' ).remove();
			}
		}

		const statusElement = modal.find( '.payment-status' );
		const config = window.kaspabuy_payment_vars || {};
		const messages = config.i18n || {};
		let timer = null;
		let checks = 0;
		let requestInFlight = false;
		let finished = false;
		let opener = null;
		const maximumChecks = 120;

		function openModal( trigger ) {
			opener = trigger || null;
			modal.addClass( 'is-open' ).attr( 'aria-hidden', 'false' );
			$( document.body ).addClass( 'kaspa-payment-modal-open' );
			modal.find( '.kaspa-payment-close' ).trigger( 'focus' );
			startChecking();
		}

		function closeModal() {
			modal.removeClass( 'is-open' ).attr( 'aria-hidden', 'true' );
			$( document.body ).removeClass( 'kaspa-payment-modal-open' );
			stopChecking();
			if ( opener ) {
				$( opener ).trigger( 'focus' );
			}
		}

		function stopChecking() {
			if ( timer ) {
				window.clearInterval( timer );
				timer = null;
			}
		}

		function setStatus( message, successful ) {
			statusElement.find( '.status-message' )
				.text( message )
				.toggleClass( 'payment-success', Boolean( successful ) );
			statusElement.find( '.loading-spinner' ).toggle( ! successful );
		}

		function updatePaymentAmounts( data ) {
			if ( ! data ) {
				return;
			}
			if ( typeof data.required_amount !== 'undefined' ) {
				statusElement.find( '.kaspa-required-amount' ).text( data.required_amount );
			}
			if ( typeof data.paid_amount !== 'undefined' ) {
				statusElement.find( '.kaspa-paid-amount' ).text( data.paid_amount );
			}
		}

		function requireRefresh() {
			finished = true;
			requestInFlight = false;
			stopChecking();
			setStatus( messages.refresh_required || 'Refresh the page to continue checking payment.', false );
			statusElement.find( '.loading-spinner' ).hide();
		}

		// WordPress can return a bare -1, including with an HTTP 200 response.
		function isForbidden( response, status ) {
			const code = response && ( response.code || ( response.data && response.data.code ) );
			return status === 401 || status === 403 || response === -1 || response === '-1' ||
				code === 'invalid_nonce' || code === 'forbidden';
		}

		function stopIfUnconfigured( response ) {
			if ( ! response || ! response.data || response.data.code !== 'kaspabuy_missing_server' ) {
				return false;
			}
			finished = true;
			requestInFlight = false;
			stopChecking();
			modal.find( '.kaspa-payment-info' ).empty().append(
				$( '<p role="alert">' ).text( response.data.message )
			);
			return true;
		}

		function handleResponse( response ) {
			requestInFlight = false;
			if ( stopIfUnconfigured( response ) ) {
				return;
			}
			if ( isForbidden( response ) ) {
				requireRefresh();
				return;
			}
			if ( ! response || ! response.data ) {
				setStatus( messages.check_failed, false );
				return;
			}
			updatePaymentAmounts( response.data );
			if ( response.success && response.data.status === 'completed' ) {
				finished = true;
				stopChecking();
				setStatus( response.data.message || messages.payment_confirmed, true );
				if ( response.data.redirect ) {
					const redirect = document.createElement( 'a' );
					redirect.href = response.data.redirect;
					if ( redirect.origin === window.location.origin && [ 'http:', 'https:' ].includes( redirect.protocol ) ) {
						window.setTimeout( function () { window.location.href = redirect.href; }, 1500 );
					}
				}
				return;
			}

			if ( response.success ) {
				setStatus( response.data.message || messages.waiting_payment, false );
			} else {
				setStatus( response.data.message || messages.check_failed, false );
			}
		}

		function requestPaymentStatus( url, allowFallback ) {
			$.ajax( {
				url: url,
				method: 'POST',
				dataType: 'json',
				cache: false,
				timeout: 35000,
				data: {
					action: 'kaspabuy_check_payment',
					nonce: config.nonce,
					order_id: statusElement.data( 'order-id' ),
					order_key: statusElement.data( 'order-key' )
				}
			} ).done( handleResponse ).fail( function ( xhr ) {
				let response = xhr && xhr.responseJSON;
				if ( ! response && xhr && xhr.responseText ) {
					try {
						response = JSON.parse( xhr.responseText );
					} catch ( error ) {
						response = null;
					}
				}

				if ( stopIfUnconfigured( response ) ) {
					return;
				}
				if ( isForbidden( response, xhr && xhr.status ) ) {
					requireRefresh();
					return;
				}

				// Preserve a meaningful JSON error from the primary endpoint. Only
				// switch transports for network failures or non-JSON responses.
				const fallbackUrl = config.fallback_url || '';
				if ( allowFallback && timer && fallbackUrl && fallbackUrl !== url && ! response ) {
					requestPaymentStatus( fallbackUrl, false );
					return;
				}
				requestInFlight = false;

				let message = response && response.data && response.data.message
					? response.data.message
					: messages.check_failed;
				if ( ! response ) {
					message += xhr && xhr.status ? ' (HTTP ' + xhr.status + ')' : ' (Network/JSON)';
				}
				updatePaymentAmounts( response && response.data );
				setStatus( message, false );
			} );
		}

		function checkPayment() {
			if ( finished || requestInFlight || ! timer ) {
				return;
			}
			if ( ! config.nonce || ! config.ajax_url ) {
				requireRefresh();
				return;
			}

			checks += 1;
			if ( checks > maximumChecks ) {
				stopChecking();
				setStatus( messages.timed_out, false );
				statusElement.find( '.loading-spinner' ).hide();
				return;
			}

			requestInFlight = true;
			requestPaymentStatus( config.ajax_url, true );
		}

		function startChecking() {
			if ( finished ) {
				return;
			}
			stopChecking();
			checks = 0;
			setStatus( messages.waiting_payment, false );
			timer = window.setInterval( checkPayment, config.check_interval || 15000 );
			checkPayment();
		}

		$( '.show-kaspa-payment-popup' ).on( 'click', function () {
			openModal( this );
		} );

		modal.find( '.kaspa-payment-close' ).on( 'click', function () {
			closeModal();
		} );

		$( window ).on( 'click', function ( event ) {
			if ( event.target === modal[ 0 ] ) {
				closeModal();
			}
		} );

		$( document ).on( 'keydown.kaspabuyPayment', function ( event ) {
			if ( event.key === 'Escape' && modal.hasClass( 'is-open' ) ) {
				closeModal();
			}
		} );

		modal.find( '.copy-address' ).on( 'click', function () {
			const button = $( this );
			const originalText = button.text();
			const address = String( button.data( 'address' ) || '' );
			const copyPromise = navigator.clipboard && window.isSecureContext
				? navigator.clipboard.writeText( address )
				: Promise.reject();

			copyPromise.then( function () {
				button.text( messages.copied );
			} ).catch( function () {
				const input = $( '<textarea>' ).val( address ).appendTo( 'body' ).select();
				const copied = document.execCommand( 'copy' );
				input.remove();
				button.text( copied ? messages.copied : messages.copy_failed );
			} ).finally( function () {
				window.setTimeout( function () { button.text( originalText ); }, 2000 );
			} );
		} );

		if ( new URLSearchParams( window.location.search ).get( 'show_kaspa_payment' ) === 'yes' ) {
			window.setTimeout( function () { $( '.show-kaspa-payment-popup' ).first().trigger( 'click' ); }, 300 );
		}
	} );
}( jQuery ) );
