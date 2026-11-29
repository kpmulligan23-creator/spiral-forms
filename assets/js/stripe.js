/* Spiral Forms — Stripe card payments (Payment Element, card only).
 *
 * Card details go from Stripe's iframe straight to Stripe. This file only turns them into a
 * PaymentMethod id (pm_…) that is posted with the form; the server works out the amount and
 * charges it. If the bank asks for 3-D Secure, the server answers requires_action and this file
 * shows Stripe's verification, then asks the server to finish (spiral_forms_payment_complete).
 */
( function () {
	'use strict';

	var cfg = window.SpiralForms;
	if ( ! cfg || ! window.Stripe || ! window.Promise ) {
		return;
	}
	var MIN = 50;

	function mount( form ) {
		return form.querySelector( '[data-sf-stripe]' );
	}

	function isShown( el ) {
		var wrap = el && el.closest( '[data-sf-field]' );
		return !! el && ! ( wrap && wrap.hidden );
	}

	function cardId( form ) {
		var wrap = mount( form ).closest( '[data-sf-field]' );
		return wrap ? wrap.getAttribute( 'data-sf-field' ) : '_form';
	}

	/** Total in cents from the visible Payment Items (the server recalculates it). */
	function cents( form ) {
		var total = 0;
		form.querySelectorAll( '[data-sf-price]' ).forEach( function ( el ) {
			if ( isShown( el ) ) {
				total += parseInt( el.getAttribute( 'data-sf-price' ), 10 ) || 0;
			}
		} );
		form.querySelectorAll( '[data-sf-price-user]' ).forEach( function ( el ) {
			if ( isShown( el ) ) {
				var v = parseFloat( String( el.value ).replace( /[^0-9.]/g, '' ) );
				total += isNaN( v ) ? 0 : Math.round( v * 100 );
			}
		} );
		return total;
	}

	function money( form, c ) {
		var el = mount( form );
		return ( el.getAttribute( 'data-symbol' ) || '$' ) + ( c / 100 ).toFixed( 2 ).replace( /\B(?=(\d{3})+(?!\d))/g, ',' );
	}

	function update( form ) {
		var s = form._sfStripe;
		if ( ! s ) {
			return;
		}
		var c = cents( form );
		var out = form.querySelector( '[data-sf-total]' );
		if ( out ) {
			out.textContent = money( form, c );
		}
		if ( c >= MIN && c !== s.amount ) {
			s.amount = c;
			s.elements.update( { amount: c } );
		}
	}

	function setup( form ) {
		var el = mount( form );
		if ( ! el || form._sfStripe ) {
			return;
		}
		var stripe = window.Stripe( el.getAttribute( 'data-pk' ) );
		var amount = Math.max( cents( form ), MIN );
		var elements = stripe.elements( {
			mode: 'payment',
			amount: amount,
			currency: el.getAttribute( 'data-currency' ) || 'usd',
			paymentMethodCreation: 'manual',
			paymentMethodTypes: [ 'card' ],
			appearance: { theme: 'stripe', variables: { borderRadius: '4px' } },
		} );
		elements.create( 'payment', { layout: 'tabs' } ).mount( el );
		form._sfStripe = { stripe: stripe, elements: elements, amount: amount };
		update( form );
	}

	function cardError( form, message ) {
		var errors = {};
		errors[ cardId( form ) ] = message;
		return { errors: errors, message: cfg.i18n.fix || message };
	}

	function hidden( form, name, value ) {
		var input = form.querySelector( 'input[name="' + name + '"]' );
		if ( ! input ) {
			input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = name;
			form.appendChild( input );
		}
		input.value = value;
	}

	function billing( form ) {
		var out = {};
		var name = [];
		var nameWrap = form.querySelector( '.sf-field-name:not([hidden])' );
		if ( nameWrap ) {
			nameWrap.querySelectorAll( 'input' ).forEach( function ( i ) {
				if ( i.value ) {
					name.push( i.value );
				}
			} );
		}
		if ( name.length ) {
			out.name = name.join( ' ' );
		}
		var email = form.querySelector( '.sf-field-email:not([hidden]) input' );
		if ( email && email.value ) {
			out.email = email.value;
		}
		return out;
	}

	function attemptId() {
		var a = new Uint8Array( 16 );
		( window.crypto || window.msCrypto ).getRandomValues( a );
		return Array.prototype.map.call( a, function ( b ) {
			return ( '0' + b.toString( 16 ) ).slice( -2 );
		} ).join( '' );
	}

	// 1) Before posting: turn the card into a PaymentMethod (a fresh one for every attempt).
	cfg.beforeSend.push( function ( form ) {
		var s = form._sfStripe;
		hidden( form, 'sf_payment_method', '' );
		// One attempt ID per form visit (never in the cached HTML), reused on retries so the
		// server can recognise a payment that already went through.
		if ( ! form._sfAttempt ) {
			form._sfAttempt = attemptId();
		}
		hidden( form, 'sf_attempt', form._sfAttempt );
		if ( ! s || ! isShown( mount( form ) ) || cents( form ) <= 0 ) {
			return Promise.resolve();
		}
		var btn = form.querySelector( '.sf-submit' );
		if ( btn && cfg.i18n.paying ) {
			btn.textContent = cfg.i18n.paying;
		}
		return s.elements.submit().then( function ( r ) {
			if ( r.error ) {
				throw cardError( form, r.error.message );
			}
			return s.stripe.createPaymentMethod( { elements: s.elements, params: { billing_details: billing( form ) } } );
		} ).then( function ( r ) {
			if ( r.error ) {
				throw cardError( form, r.error.message );
			}
			hidden( form, 'sf_payment_method', r.paymentMethod.id );
		}, function ( err ) {
			throw err && err.errors ? err : cardError( form, ( err && err.message ) || cfg.i18n.error );
		} );
	} );

	// 2) After posting: if the bank wants verification, show it, then let the server finish.
	cfg.afterResponse.push( function ( form, res ) {
		var s = form._sfStripe;
		if ( ! s || ! res || ! res.success || ! res.data || ! res.data.requires_action ) {
			return res;
		}
		var token = res.data.token;
		return s.stripe.handleNextAction( { clientSecret: res.data.client_secret } ).then( function () {
			// Whatever happened in the popup, the server checks with Stripe and decides.
			var body = new FormData();
			body.append( 'action', 'spiral_forms_payment_complete' );
			body.append( 'token', token );
			return fetch( cfg.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( r ) {
				return r.json();
			} );
		} );
	} );

	document.addEventListener( 'input', onChange );
	document.addEventListener( 'change', onChange );
	function onChange( e ) {
		var form = e.target.closest && e.target.closest( '.sf-form' );
		if ( form && form._sfStripe ) {
			update( form );
		}
	}

	function init() {
		document.querySelectorAll( '.sf-form' ).forEach( setup );
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
