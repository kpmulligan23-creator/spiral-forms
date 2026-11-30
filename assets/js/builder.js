/* Spiral Forms builder. Plain JS + jQuery UI Sortable (bundled with WordPress). */
( function ( $ ) {
	'use strict';

	var cfg = window.SpiralFormsBuilder;
	var t = cfg.i18n;
	var $data = $( '#sf-form-data' );
	var state = JSON.parse( $data.val() || '{}' );
	state.fields = state.fields || [];
	state.settings = state.settings || {};
	state.settings.notifications = state.settings.notifications || [];

	var typeMap = {};
	cfg.types.forEach( function ( ty ) {
		typeMap[ ty.type ] = ty;
	} );

	var openIndex = -1;

	function esc( s ) {
		return String( s == null ? '' : s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}

	function slug( s ) {
		return String( s || '' ).toLowerCase().replace( /[^a-z0-9]+/g, '_' ).replace( /^_+|_+$/g, '' ).slice( 0, 40 ) || 'field';
	}

	function uniqueId( base, skipIndex ) {
		var id = base, n = 2;
		var taken = function ( v ) {
			return state.fields.some( function ( f, i ) {
				return i !== skipIndex && f.id === v;
			} );
		};
		while ( taken( id ) ) {
			id = base + '_' + n++;
		}
		return id;
	}

	function sync() {
		var out = JSON.parse( JSON.stringify( state ) );
		out.fields.forEach( function ( f ) {
			delete f._auto;
		} );
		$data.val( JSON.stringify( out ) );
	}

	/* ---------- Fields ---------- */

	function renderPalette() {
		var html = '';
		cfg.types.forEach( function ( ty ) {
			html += '<button type="button" class="button sf-add-field" data-type="' + esc( ty.type ) + '">' + esc( ty.label ) + '</button>';
		} );
		$( '#sf-palette-buttons' ).html( html );
	}

	function input( key, label, value, type ) {
		return '<p><label>' + esc( label ) + '<br><input type="' + ( type || 'text' ) + '"' + ( type === 'number' ? ' step="any"' : '' ) + ' class="widefat" data-key="' + key + '" value="' + esc( value ) + '"></label></p>';
	}

	function fieldBody( f ) {
		var ty = typeMap[ f.type ] || {};
		var html = '';
		var pay = f.type === 'payment_single';
		var userAmount = pay && f.format === 'user';
		html += input( 'label', t.label, f.label );
		html += input( 'id', t.fieldId, f.id );
		if ( f.type === 'captcha' ) {
			html += '<p><label>' + esc( t.captchaType ) + '<br><select data-key="captcha_type">'
				+ '<option value="math"' + ( f.captcha_type !== 'qa' ? ' selected' : '' ) + '>' + esc( t.captchaMath ) + '</option>'
				+ '<option value="qa"' + ( f.captcha_type === 'qa' ? ' selected' : '' ) + '>' + esc( t.captchaQa ) + '</option>'
				+ '</select></label></p>';
			if ( f.captcha_type === 'qa' ) {
				html += '<p><label>' + esc( t.captchaPairs ) + '<br><textarea class="widefat code" rows="4" data-key="qa" placeholder="What color is the sky? | blue">'
					+ esc( ( f.qa || [] ).map( function ( p ) {
						return p.q + ' | ' + p.a;
					} ).join( '\n' ) ) + '</textarea></label></p>';
			}
			html += '<p class="description">' + esc( t.captchaNote ) + '</p>';
		} else if ( f.type === 'stripe_card' ) {
			html += '<p class="description">' + esc( t.cardNote ) + '</p>';
		} else if ( ! pay || userAmount ) {
			html += '<p><label><input type="checkbox" data-key="required"' + ( f.required ? ' checked' : '' ) + '> ' + esc( t.required ) + '</label></p>';
		}
		if ( pay ) {
			html += '<p><label>' + esc( t.priceFormat ) + '<br><select data-key="format">'
				+ [ [ 'single', t.priceSingle ], [ 'hidden', t.priceHidden ], [ 'user', t.priceUser ] ].map( function ( o ) {
					return '<option value="' + o[ 0 ] + '"' + ( ( f.format || 'single' ) === o[ 0 ] ? ' selected' : '' ) + '>' + esc( o[ 1 ] ) + '</option>';
				} ).join( '' )
				+ '</select></label></p>';
			html += userAmount ? input( 'min', t.minAmount, f.min, 'number' ) : input( 'price', t.price, f.price, 'number' );
		}
		if ( ty.options ) {
			html += '<p><label>' + esc( t.options ) + '<br><textarea class="widefat" rows="5" data-key="options">' + esc( ( f.options || [] ).join( '\n' ) ) + '</textarea></label></p>';
		}
		if ( [ 'checkbox', 'radio', 'date', 'address', 'file', 'stripe_card' ].indexOf( f.type ) === -1 && ! ( f.type === 'name' && f.format === 'first-last' ) && ( ! pay || userAmount ) ) {
			html += input( 'placeholder', t.placeholder, f.placeholder );
		}
		if ( f.type === 'file' ) {
			html += input( 'extensions', t.extensions, f.extensions || cfg.defaultExtensions );
			html += '<div class="sf-row">' + input( 'max_size', t.maxSize, f.max_size, 'number' ) + input( 'max_files', t.maxFiles, f.max_files || 1, 'number' ) + '</div>';
		}
		if ( f.type === 'number' ) {
			html += '<div class="sf-row">' + input( 'min', t.min, f.min, 'number' ) + input( 'max', t.max, f.max, 'number' ) + '</div>';
		}
		html += '<p><label>' + esc( t.description ) + '<br><textarea class="widefat" rows="2" data-key="description">' + esc( f.description ) + '</textarea></label></p>';
		if ( f.type === 'name' ) {
			html += '<p><label>' + esc( t.nameFormat ) + '<br><select data-key="format">'
				+ '<option value=""' + ( f.format !== 'first-last' ? ' selected' : '' ) + '>' + esc( t.nameSimple ) + '</option>'
				+ '<option value="first-last"' + ( f.format === 'first-last' ? ' selected' : '' ) + '>' + esc( t.nameFirstLast ) + '</option>'
				+ '</select></label></p>';
		}
		if ( [ 'address', 'file', 'stripe_card', 'payment_single', 'captcha' ].indexOf( f.type ) === -1 && ! ( f.type === 'name' && f.format === 'first-last' ) ) {
			html += input( 'default', t.default, f.default );
		}
		html += input( 'css_class', t.cssClass, f.css_class );
		html += '<p><label><input type="checkbox" data-key="hide_label"' + ( parseInt( f.hide_label, 10 ) ? ' checked' : '' ) + '> ' + esc( t.hideLabel ) + '</label></p>';
		if ( f.type !== 'captcha' ) {
			html += conditionalUI( f ); // The captcha is always shown, so bots can't switch it off.
		}
		return html;
	}

	function conditionalUI( f ) {
		var c = f.conditional || {};
		var others = state.fields.filter( function ( o ) {
			return o.id !== f.id;
		} );
		var html = '<div class="sf-cond">'
			+ '<p><label><input type="checkbox" data-cond="enabled"' + ( c.enabled ? ' checked' : '' ) + ( others.length ? '' : ' disabled' ) + '> ' + esc( t.condEnable ) + '</label></p>';
		if ( ! c.enabled ) {
			return html + '</div>';
		}
		html += '<p class="sf-cond-head"><select data-cond="action">'
			+ '<option value="show"' + ( c.action !== 'hide' ? ' selected' : '' ) + '>' + esc( t.condShow ) + '</option>'
			+ '<option value="hide"' + ( c.action === 'hide' ? ' selected' : '' ) + '>' + esc( t.condHide ) + '</option>'
			+ '</select> ' + esc( t.condWhen ) + ' <select data-cond="match">'
			+ '<option value="all"' + ( c.match !== 'any' ? ' selected' : '' ) + '>' + esc( t.condAll ) + '</option>'
			+ '<option value="any"' + ( c.match === 'any' ? ' selected' : '' ) + '>' + esc( t.condAny ) + '</option>'
			+ '</select> ' + esc( t.condOfThese ) + '</p>';
		( c.rules || [] ).forEach( function ( r, ri ) {
			var target = state.fields.filter( function ( o ) {
				return o.id === r.field;
			} )[ 0 ];
			html += '<div class="sf-cond-rule" data-rule="' + ri + '"><select data-rkey="field">';
			others.forEach( function ( o ) {
				html += '<option value="' + esc( o.id ) + '"' + ( o.id === r.field ? ' selected' : '' ) + '>' + esc( o.label || o.id ) + '</option>';
			} );
			html += '</select> <select data-rkey="operator">';
			[ [ 'is', t.opIs ], [ 'is_not', t.opIsNot ], [ 'contains', t.opContains ], [ 'empty', t.opEmpty ], [ 'not_empty', t.opNotEmpty ] ].forEach( function ( op ) {
				html += '<option value="' + op[ 0 ] + '"' + ( r.operator === op[ 0 ] ? ' selected' : '' ) + '>' + esc( op[ 1 ] ) + '</option>';
			} );
			html += '</select> ';
			if ( r.operator !== 'empty' && r.operator !== 'not_empty' ) {
				if ( target && target.options && target.options.length && r.operator !== 'contains' ) {
					html += '<select data-rkey="value"><option value=""></option>';
					target.options.forEach( function ( o ) {
						html += '<option value="' + esc( o ) + '"' + ( o === r.value ? ' selected' : '' ) + '>' + esc( o ) + '</option>';
					} );
					html += '</select>';
				} else {
					html += '<input type="text" data-rkey="value" value="' + esc( r.value ) + '">';
				}
			}
			html += ' <button type="button" class="button-link sf-rule-del" title="' + esc( t.remove ) + '"><span class="dashicons dashicons-no-alt"></span></button></div>';
		} );
		html += '<p><button type="button" class="button button-small sf-rule-add">' + esc( t.condAddRule ) + '</button></p></div>';
		return html;
	}

	function rerenderBody( $card ) {
		var f = state.fields[ $card.data( 'index' ) ];
		$card.find( '.sf-field-body' ).html( fieldBody( f ) );
		sync();
	}

	function newRule( f ) {
		var other = state.fields.filter( function ( o ) {
			return o.id !== f.id;
		} )[ 0 ];
		return { field: other ? other.id : '', operator: 'is', value: '' };
	}

	function renderFields() {
		var $list = $( '#sf-fields' );
		if ( ! state.fields.length ) {
			$list.html( '<li class="sf-no-fields">' + esc( t.noFields ) + '</li>' );
			sync();
			return;
		}
		var html = '';
		state.fields.forEach( function ( f, i ) {
			var ty = typeMap[ f.type ] || { label: f.type };
			var open = i === openIndex;
			html += '<li class="sf-field-card' + ( open ? ' is-open' : '' ) + '" data-index="' + i + '">'
				+ '<div class="sf-field-head">'
				+ '<span class="sf-handle dashicons dashicons-move" title="Drag"></span>'
				+ '<button type="button" class="sf-toggle" aria-expanded="' + open + '">'
				+ '<strong class="sf-field-title">' + esc( f.label || '(' + ty.label + ')' ) + '</strong>'
				+ ( f.required ? ' <span class="sf-req">*</span>' : '' )
				+ ' <span class="sf-type">' + esc( ty.label ) + '</span>'
				+ ' <code class="sf-id">{field:' + esc( f.id ) + '}</code>'
				+ '</button>'
				+ '<span class="sf-actions">'
				+ '<button type="button" class="button-link sf-up" title="' + esc( t.moveUp ) + '"><span class="dashicons dashicons-arrow-up-alt2"></span></button>'
				+ '<button type="button" class="button-link sf-down" title="' + esc( t.moveDown ) + '"><span class="dashicons dashicons-arrow-down-alt2"></span></button>'
				+ '<button type="button" class="button-link sf-dup" title="' + esc( t.duplicate ) + '"><span class="dashicons dashicons-admin-page"></span></button>'
				+ '<button type="button" class="button-link sf-del" title="' + esc( t.remove ) + '"><span class="dashicons dashicons-trash"></span></button>'
				+ '</span></div>'
				+ '<div class="sf-field-body"' + ( open ? '' : ' hidden' ) + '>' + fieldBody( f ) + '</div>'
				+ '</li>';
		} );
		$list.html( html );
		sync();
		renderTagList();
	}

	function move( from, to ) {
		if ( to < 0 || to >= state.fields.length ) {
			return;
		}
		var f = state.fields.splice( from, 1 )[ 0 ];
		state.fields.splice( to, 0, f );
		if ( openIndex === from ) {
			openIndex = to;
		}
		renderFields();
	}

	$( document ).on( 'click', '.sf-add-field', function () {
		var type = $( this ).data( 'type' );
		var ty = typeMap[ type ];
		if ( type === 'stripe_card' && state.fields.some( function ( x ) { return x.type === 'stripe_card'; } ) ) {
			window.alert( t.oneCard );
			return;
		}
		var f = {
			id: uniqueId( slug( ty.label ) ),
			type: type,
			label: ty.label,
			required: 0,
			placeholder: '',
			description: '',
			default: '',
			options: ty.options ? [ t.newChoice, 'Second choice', 'Third choice' ] : [],
			css_class: '',
			min: '',
			max: '',
			format: type === 'name' ? 'first-last' : ( type === 'payment_single' ? 'single' : '' ),
			price: type === 'payment_single' ? '10.00' : '',
			extensions: type === 'file' ? cfg.defaultExtensions : '',
			max_size: type === 'file' ? 10 : '',
			max_files: 1,
			conditional: { enabled: 0, action: 'show', match: 'all', rules: [] },
			hide_label: 0,
			captcha_type: 'math',
			qa: [],
			_auto: true,
		};
		state.fields.push( f );
		openIndex = state.fields.length - 1;
		renderFields();
		var $card = $( '#sf-fields .sf-field-card' ).last();
		$card[ 0 ].scrollIntoView( { behavior: 'smooth', block: 'center' } );
		$card.find( '[data-key="label"]' ).trigger( 'focus' ).trigger( 'select' );
	} );

	$( '#sf-fields' )
		.on( 'click', '.sf-toggle', function () {
			var i = $( this ).closest( '.sf-field-card' ).data( 'index' );
			openIndex = openIndex === i ? -1 : i;
			renderFields();
		} )
		.on( 'click', '.sf-up', function () {
			var i = $( this ).closest( '.sf-field-card' ).data( 'index' );
			move( i, i - 1 );
		} )
		.on( 'click', '.sf-down', function () {
			var i = $( this ).closest( '.sf-field-card' ).data( 'index' );
			move( i, i + 1 );
		} )
		.on( 'click', '.sf-dup', function () {
			var i = $( this ).closest( '.sf-field-card' ).data( 'index' );
			var copy = JSON.parse( JSON.stringify( state.fields[ i ] ) );
			copy.id = uniqueId( copy.id );
			delete copy._auto;
			state.fields.splice( i + 1, 0, copy );
			openIndex = i + 1;
			renderFields();
		} )
		.on( 'click', '.sf-del', function () {
			if ( ! window.confirm( t.confirmDel ) ) {
				return;
			}
			var i = $( this ).closest( '.sf-field-card' ).data( 'index' );
			state.fields.splice( i, 1 );
			openIndex = -1;
			renderFields();
		} )
		.on( 'change', '[data-cond]', function () {
			var $card = $( this ).closest( '.sf-field-card' );
			var f = state.fields[ $card.data( 'index' ) ];
			f.conditional = f.conditional && f.conditional.rules ? f.conditional : { enabled: 0, action: 'show', match: 'all', rules: [] };
			var key = $( this ).data( 'cond' );
			f.conditional[ key ] = this.type === 'checkbox' ? ( this.checked ? 1 : 0 ) : $( this ).val();
			if ( key === 'enabled' && f.conditional.enabled && ! f.conditional.rules.length ) {
				f.conditional.rules.push( newRule( f ) );
			}
			rerenderBody( $card );
		} )
		.on( 'input change', '[data-rkey]', function ( e ) {
			var $card = $( this ).closest( '.sf-field-card' );
			var f = state.fields[ $card.data( 'index' ) ];
			var rule = f.conditional.rules[ $( this ).closest( '.sf-cond-rule' ).data( 'rule' ) ];
			var key = $( this ).data( 'rkey' );
			rule[ key ] = $( this ).val();
			if ( key !== 'value' && e.type === 'change' ) {
				if ( key === 'field' ) {
					rule.value = '';
				}
				rerenderBody( $card );
			} else {
				sync();
			}
		} )
		.on( 'click', '.sf-rule-add', function () {
			var $card = $( this ).closest( '.sf-field-card' );
			var f = state.fields[ $card.data( 'index' ) ];
			f.conditional.rules.push( newRule( f ) );
			rerenderBody( $card );
		} )
		.on( 'click', '.sf-rule-del', function () {
			var $card = $( this ).closest( '.sf-field-card' );
			var f = state.fields[ $card.data( 'index' ) ];
			f.conditional.rules.splice( $( this ).closest( '.sf-cond-rule' ).data( 'rule' ), 1 );
			if ( ! f.conditional.rules.length ) {
				f.conditional.enabled = 0;
			}
			rerenderBody( $card );
		} )
		.on( 'input change', '[data-key]', function ( e ) {
			var $card = $( this ).closest( '.sf-field-card' );
			var i = $card.data( 'index' );
			var f = state.fields[ i ];
			var key = $( this ).data( 'key' );
			var val = this.type === 'checkbox' ? ( this.checked ? 1 : 0 ) : $( this ).val();

			if ( key === 'qa' ) {
				val = val.split( '\n' ).map( function ( line ) {
					var bits = line.split( '|' );
					return { q: ( bits[ 0 ] || '' ).trim(), a: bits.slice( 1 ).join( '|' ).trim() };
				} ).filter( function ( p ) {
					return p.q && p.a;
				} );
			}
			if ( key === 'options' ) {
				val = val.split( '\n' ).map( function ( s ) {
					return s.trim();
				} ).filter( Boolean );
			}
			if ( key === 'id' ) {
				f._auto = false;
				if ( e.type === 'change' ) {
					val = uniqueId( slug( val ), i );
					$( this ).val( val );
				}
			}
			f[ key ] = val;
			if ( key === 'format' || key === 'captcha_type' ) {
				rerenderBody( $card );
				return;
			}

			if ( key === 'label' && f._auto ) {
				f.id = uniqueId( slug( val ), i );
				$card.find( '[data-key="id"]' ).val( f.id );
			}

			// Update header without a full re-render (keeps focus).
			var ty = typeMap[ f.type ] || { label: f.type };
			$card.find( '.sf-field-title' ).text( f.label || '(' + ty.label + ')' );
			$card.find( '.sf-id' ).text( '{field:' + f.id + '}' );
			$card.find( '.sf-req' ).remove();
			if ( f.required ) {
				$card.find( '.sf-field-title' ).after( ' <span class="sf-req">*</span>' );
			}
			sync();
			if ( key === 'id' || key === 'label' ) {
				renderTagList();
			}
		} );

	$( '#sf-fields' ).sortable( {
		handle: '.sf-handle',
		items: '> .sf-field-card',
		placeholder: 'sf-sort-placeholder',
		forcePlaceholderSize: true,
		update: function () {
			var order = $( '#sf-fields' ).children( '.sf-field-card' ).map( function () {
				return $( this ).data( 'index' );
			} ).get();
			var openField = state.fields[ openIndex ];
			state.fields = order.map( function ( i ) {
				return state.fields[ i ];
			} );
			openIndex = openField ? state.fields.indexOf( openField ) : -1;
			renderFields();
		},
	} );

	/* ---------- Settings ---------- */

	// Receipt email dropdown lists the form's Email fields.
	function renderReceiptOptions() {
		var $sel = $( '#sf-s-payment_receipt_field' );
		var html = '<option value="">' + esc( t.noReceipt ) + '</option>';
		state.fields.forEach( function ( f ) {
			if ( f.type === 'email' ) {
				html += '<option value="' + esc( f.id ) + '">' + esc( f.label || f.id ) + '</option>';
			}
		} );
		$sel.html( html ).val( state.settings.payment_receipt_field || '' );
		$( '.sf-when-payment' ).toggle( state.fields.some( function ( f ) {
			return f.type === 'stripe_card';
		} ) );
	}

	function renderSettings() {
		renderReceiptOptions();
		$( '[data-setting]' ).each( function () {
			var key = $( this ).data( 'setting' );
			var val = state.settings[ key ];
			if ( this.type === 'checkbox' ) {
				this.checked = !! parseInt( val, 10 );
			} else if ( this.type === 'radio' ) {
				this.checked = this.value === val;
			} else {
				$( this ).val( val == null ? '' : val );
			}
		} );
		toggleConfirm();
		initColorPickers();
	}

	// WordPress color picker for the Appearance colors. Empty = keep the theme/default color.
	function initColorPickers() {
		if ( ! $.fn.wpColorPicker ) {
			return; // Falls back to a plain text box (#hex).
		}
		$( '.sf-color' ).each( function () {
			var $input = $( this );
			var key = $input.data( 'setting' );
			if ( $input.closest( '.wp-picker-container' ).length ) {
				return;
			}
			$input.wpColorPicker( {
				change: function ( e, ui ) {
					state.settings[ key ] = ui.color.toString();
					sync();
				},
				clear: function () {
					state.settings[ key ] = '';
					sync();
				},
			} );
		} );
	}

	function toggleConfirm() {
		var redirect = state.settings.confirmation_type === 'redirect';
		$( '.sf-when-message' ).toggle( ! redirect );
		$( '.sf-when-redirect' ).toggle( redirect );
	}

	$( document ).on( 'input change', '[data-setting]', function () {
		var key = $( this ).data( 'setting' );
		if ( this.type === 'checkbox' ) {
			state.settings[ key ] = this.checked ? 1 : 0;
		} else if ( this.type === 'radio' ) {
			if ( this.checked ) {
				state.settings[ key ] = this.value;
			}
		} else {
			state.settings[ key ] = $( this ).val();
		}
		toggleConfirm();
		sync();
	} );

	/* ---------- Notifications ---------- */

	function nInput( i, key, label, value, wide ) {
		return '<p><label>' + esc( label ) + '<br><input type="text" class="' + ( wide ? 'large-text' : 'regular-text' ) + '" data-n="' + i + '" data-nkey="' + key + '" value="' + esc( value ) + '"></label></p>';
	}

	function tagSelect( i, key ) {
		var opts = '<option value="">' + esc( t.insertTag ) + '</option>';
		state.fields.forEach( function ( f ) {
			opts += '<option value="{field:' + esc( f.id ) + '}">' + esc( f.label || f.id ) + '</option>';
		} );
		Object.keys( cfg.smartTags ).forEach( function ( tag ) {
			if ( tag.indexOf( 'FIELD_ID' ) === -1 ) {
				opts += '<option value="' + esc( tag ) + '">' + esc( tag ) + '</option>';
			}
		} );
		return '<select class="sf-insert-tag" data-n="' + i + '" data-nkey="' + key + '">' + opts + '</select>';
	}

	function renderNotifications() {
		var html = '';
		state.settings.notifications.forEach( function ( n, i ) {
			html += '<div class="sf-notification postbox">'
				+ '<div class="sf-n-head"><label><input type="checkbox" data-n="' + i + '" data-nkey="enabled"' + ( parseInt( n.enabled, 10 ) ? ' checked' : '' ) + '> <strong>' + esc( n.label || t.notification + ' ' + ( i + 1 ) ) + '</strong></label>'
				+ ' <button type="button" class="button-link sf-n-del" data-n="' + i + '">' + esc( t.remove ) + '</button></div>'
				+ '<div class="sf-n-body">'
				+ nInput( i, 'label', t.name, n.label )
				+ '<div class="sf-with-tag">' + nInput( i, 'to', t.sendTo, n.to ) + tagSelect( i, 'to' ) + '</div>'
				+ '<div class="sf-with-tag">' + nInput( i, 'subject', t.subject, n.subject, true ) + tagSelect( i, 'subject' ) + '</div>'
				+ '<p><label>' + esc( t.message ) + '<br><textarea class="large-text" rows="7" data-n="' + i + '" data-nkey="message">' + esc( n.message ) + '</textarea></label>' + tagSelect( i, 'message' ) + '</p>'
				+ '<div class="sf-row">' + nInput( i, 'from_name', t.fromName, n.from_name ) + nInput( i, 'from_email', t.fromEmail, n.from_email ) + '</div>'
				+ '<div class="sf-with-tag">' + nInput( i, 'reply_to', t.replyTo, n.reply_to ) + tagSelect( i, 'reply_to' ) + '</div>'
				+ ( state.fields.some( function ( f ) { return f.type === 'file'; } )
					? '<p><label><input type="checkbox" data-n="' + i + '" data-nkey="attach_files"' + ( parseInt( n.attach_files, 10 ) ? ' checked' : '' ) + '> ' + esc( t.attachFiles ) + '</label></p>'
					: '' )
				+ '</div></div>';
		} );
		$( '#sf-notifications' ).html( html );
		sync();
	}

	function renderTagList() {
		var parts = state.fields.map( function ( f ) {
			return '<code>{field:' + esc( f.id ) + '}</code>';
		} );
		Object.keys( cfg.smartTags ).forEach( function ( tag ) {
			if ( tag.indexOf( 'FIELD_ID' ) === -1 ) {
				parts.push( '<code title="' + esc( cfg.smartTags[ tag ] ) + '">' + esc( tag ) + '</code>' );
			}
		} );
		$( '#sf-tag-list' ).html( parts.join( ' ' ) );
	}

	$( '#sf-notifications' )
		.on( 'input change', 'input[data-nkey], textarea[data-nkey]', function () {
			var n = state.settings.notifications[ $( this ).data( 'n' ) ];
			var key = $( this ).data( 'nkey' );
			n[ key ] = this.type === 'checkbox' ? ( this.checked ? 1 : 0 ) : $( this ).val();
			sync();
		} )
		.on( 'change', '.sf-insert-tag', function () {
			var tag = $( this ).val();
			if ( ! tag ) {
				return;
			}
			var $target = $( '[data-n="' + $( this ).data( 'n' ) + '"][data-nkey="' + $( this ).data( 'nkey' ) + '"]' ).not( 'select' );
			var el = $target[ 0 ];
			var pos = typeof el.selectionStart === 'number' ? el.selectionStart : el.value.length;
			el.value = el.value.slice( 0, pos ) + tag + el.value.slice( pos );
			$target.trigger( 'input' );
			$( this ).val( '' );
		} )
		.on( 'click', '.sf-n-del', function () {
			if ( window.confirm( t.confirmDel ) ) {
				state.settings.notifications.splice( $( this ).data( 'n' ), 1 );
				renderNotifications();
			}
		} );

	$( '#sf-add-notification' ).on( 'click', function () {
		state.settings.notifications.push( {
			enabled: 1,
			label: t.notification + ' ' + ( state.settings.notifications.length + 1 ),
			to: '{admin_email}',
			subject: 'New entry: {form_name}',
			message: '{all_fields}',
			from_name: '{site_name}',
			from_email: '',
			reply_to: '',
		} );
		renderNotifications();
	} );


	/* ---------- Mailchimp ---------- */

	var mcLists = null;   // [ { id, name, count } ] once loaded.
	var mcFields = {};    // list id => [ { tag, name, type, required } ].

	function mcState() {
		var d = { enabled: 0, list_id: '', list_name: '', email_field: '', merge: [], tags: '', double_optin: 0, consent_field: '' };
		var mc = state.settings.mailchimp && ! Array.isArray( state.settings.mailchimp ) ? state.settings.mailchimp : {};
		Object.keys( d ).forEach( function ( k ) {
			if ( mc[ k ] === undefined ) {
				mc[ k ] = d[ k ];
			}
		} );
		state.settings.mailchimp = mc;
		return mc;
	}

	// Form fields a merge field can take its value from (name/address parts included).
	function mcSources() {
		var out = [];
		state.fields.forEach( function ( f ) {
			if ( [ 'file', 'captcha', 'stripe_card', 'payment_single' ].indexOf( f.type ) !== -1 ) {
				return;
			}
			var label = f.label || f.id;
			out.push( { v: f.id, l: label } );
			if ( f.type === 'name' ) {
				out.push( { v: f.id + '.first', l: label + ' (' + t.mcFirst + ')' } );
				out.push( { v: f.id + '.last', l: label + ' (' + t.mcLast + ')' } );
			}
			if ( f.type === 'address' ) {
				[ [ 'addr1', 'Address line 1' ], [ 'city', 'City' ], [ 'state', 'State' ], [ 'zip', 'ZIP' ] ].forEach( function ( p ) {
					out.push( { v: f.id + '.' + p[ 0 ], l: label + ' (' + p[ 1 ] + ')' } );
				} );
			}
		} );
		return out;
	}

	function options( list, selected, blank ) {
		var html = blank !== undefined ? '<option value="">' + esc( blank ) + '</option>' : '';
		list.forEach( function ( o ) {
			html += '<option value="' + esc( o.v ) + '"' + ( o.v === selected ? ' selected' : '' ) + '>' + esc( o.l ) + '</option>';
		} );
		return html;
	}

	function renderMailchimp() {
		var mc = mcState();
		var $box = $( '#sf-mailchimp' );
		if ( ! cfg.mc.ready ) {
			$box.html( '<div class="notice notice-warning inline"><p>' + esc( t.mcNoKey ) + ' <a href="' + esc( cfg.mc.settings ) + '">' + esc( t.mcSettings ) + '</a></p></div>' );
			return;
		}
		var html = '<table class="form-table" role="presentation">';
		html += '<tr><th>' + esc( t.mcEnable ) + '</th><td><label><input type="checkbox" data-mc="enabled"' + ( parseInt( mc.enabled, 10 ) ? ' checked' : '' ) + '> ' + esc( t.mcEnableLabel ) + '</label></td></tr>';

		var lists = mcLists ? mcLists.map( function ( l ) {
			return { v: l.id, l: l.name + ' (' + l.count + ')' };
		} ) : ( mc.list_id ? [ { v: mc.list_id, l: mc.list_name || mc.list_id } ] : [] );
		html += '<tr><th>' + esc( t.mcAudience ) + '</th><td><select data-mc="list_id">' + options( lists, mc.list_id, t.mcChoose ) + '</select>'
			+ ( mcLists ? '' : ' <span class="spinner is-active" style="float:none"></span>' ) + '</td></tr>';

		var emails = state.fields.filter( function ( f ) {
			return f.type === 'email';
		} ).map( function ( f ) {
			return { v: f.id, l: f.label || f.id };
		} );
		html += '<tr><th>' + esc( t.mcEmail ) + '</th><td><select data-mc="email_field">' + options( emails, mc.email_field, t.mcFirstEmail ) + '</select></td></tr>';

		var merge = mcFields[ mc.list_id ] || [];
		html += '<tr><th>' + esc( t.mcMap ) + '</th><td><div id="sf-mc-rows">';
		mc.merge.forEach( function ( row, i ) {
			var tags = merge.length ? merge.filter( function ( m ) {
				return m.tag !== 'EMAIL';
			} ).map( function ( m ) {
				return { v: m.tag, l: m.name + ' (' + m.tag + ')' + ( m.required ? ' *' : '' ) };
			} ) : [ { v: row.tag, l: row.tag } ];
			html += '<div class="sf-mc-row" data-row="' + i + '">'
				+ '<select data-mcrow="tag">' + options( tags, row.tag, t.mcMcField ) + '</select> ← '
				+ '<select data-mcrow="field">' + options( mcSources(), row.field, t.mcFormField ) + '</select> '
				+ '<button type="button" class="button-link sf-mc-del" title="' + esc( t.remove ) + '"><span class="dashicons dashicons-no-alt"></span></button></div>';
		} );
		html += '</div><p><button type="button" class="button button-small" id="sf-mc-add">' + esc( t.mcAddRow ) + '</button> '
			+ '<button type="button" class="button button-small" id="sf-mc-auto">' + esc( t.mcAuto ) + '</button></p>'
			+ '<p class="description">' + esc( t.mcMapNote ) + '</p></td></tr>';

		html += '<tr><th>' + esc( t.mcTags ) + '</th><td><input type="text" class="regular-text" data-mc="tags" value="' + esc( mc.tags ) + '" placeholder="website, vip"><p class="description">' + esc( t.mcTagsNote ) + '</p></td></tr>';
		html += '<tr><th>' + esc( t.mcOptin ) + '</th><td><label><input type="checkbox" data-mc="double_optin"' + ( parseInt( mc.double_optin, 10 ) ? ' checked' : '' ) + '> ' + esc( t.mcOptinLabel ) + '</label></td></tr>';

		var boxes = state.fields.filter( function ( f ) {
			return f.type === 'checkbox';
		} ).map( function ( f ) {
			return { v: f.id, l: f.label || f.id };
		} );
		html += '<tr><th>' + esc( t.mcConsent ) + '</th><td><select data-mc="consent_field">' + options( boxes, mc.consent_field, t.mcAlways ) + '</select><p class="description">' + esc( t.mcConsentNote ) + '</p></td></tr>';
		html += '</table>';
		$box.html( html );
	}

	function mcGet( action, extra ) {
		return $.getJSON( cfg.mc.ajax, $.extend( { action: action, nonce: cfg.mc.nonce }, extra || {} ) );
	}

	function mcLoadFields( list ) {
		if ( ! list || mcFields[ list ] ) {
			renderMailchimp();
			return;
		}
		mcGet( 'spiral_forms_mc_fields', { list: list } ).done( function ( res ) {
			mcFields[ list ] = res && res.success ? res.data : [];
			renderMailchimp();
		} );
	}

	function mcOpen() {
		mcState();
		renderMailchimp();
		if ( ! cfg.mc.ready || mcLists ) {
			return;
		}
		mcGet( 'spiral_forms_mc_lists' ).done( function ( res ) {
			if ( ! res || ! res.success ) {
				$( '#sf-mailchimp' ).prepend( '<div class="notice notice-error inline"><p>' + esc( ( res && res.data && res.data.message ) || t.mcError ) + '</p></div>' );
				mcLists = [];
				return;
			}
			mcLists = res.data;
			mcLoadFields( state.settings.mailchimp.list_id );
		} );
	}

	// Typical matches: FNAME/LNAME from the name, PHONE, BIRTHDAY from a date, ADDRESS.
	function mcAutoMatch() {
		var mc = mcState();
		var merge = mcFields[ mc.list_id ] || [ { tag: 'FNAME', type: 'text' }, { tag: 'LNAME', type: 'text' }, { tag: 'PHONE', type: 'phone' } ];
		var have = mc.merge.map( function ( r ) {
			return r.tag;
		} );
		var find = function ( type ) {
			return state.fields.filter( function ( f ) {
				return f.type === type;
			} )[ 0 ];
		};
		merge.forEach( function ( m ) {
			if ( have.indexOf( m.tag ) !== -1 ) {
				return;
			}
			var src = '';
			var name = find( 'name' );
			if ( m.tag === 'FNAME' && name ) {
				src = name.id + '.first';
			} else if ( m.tag === 'LNAME' && name ) {
				src = name.id + '.last';
			} else if ( m.type === 'phone' && find( 'phone' ) ) {
				src = find( 'phone' ).id;
			} else if ( ( m.type === 'birthday' || m.type === 'date' ) && find( 'date' ) ) {
				src = find( 'date' ).id;
			} else if ( m.type === 'address' && find( 'address' ) ) {
				src = find( 'address' ).id;
			}
			if ( src ) {
				mc.merge.push( { tag: m.tag, field: src, type: m.type || '' } );
			}
		} );
		sync();
		renderMailchimp();
	}

	$( '#sf-mailchimp' )
		.on( 'change input', '[data-mc]', function () {
			var mc = mcState();
			var key = $( this ).data( 'mc' );
			mc[ key ] = this.type === 'checkbox' ? ( this.checked ? 1 : 0 ) : $( this ).val();
			if ( key === 'list_id' ) {
				var l = ( mcLists || [] ).filter( function ( x ) {
					return x.id === mc.list_id;
				} )[ 0 ];
				mc.list_name = l ? l.name : '';
				sync();
				mcLoadFields( mc.list_id );
				return;
			}
			sync();
		} )
		.on( 'change', '[data-mcrow]', function () {
			var mc = mcState();
			var row = mc.merge[ $( this ).closest( '.sf-mc-row' ).data( 'row' ) ];
			var key = $( this ).data( 'mcrow' );
			row[ key ] = $( this ).val();
			if ( key === 'tag' ) {
				var m = ( mcFields[ mc.list_id ] || [] ).filter( function ( x ) {
					return x.tag === row.tag;
				} )[ 0 ];
				row.type = m ? m.type : '';
			}
			sync();
		} )
		.on( 'click', '.sf-mc-del', function () {
			mcState().merge.splice( $( this ).closest( '.sf-mc-row' ).data( 'row' ), 1 );
			sync();
			renderMailchimp();
		} )
		.on( 'click', '#sf-mc-add', function () {
			mcState().merge.push( { tag: '', field: '', type: '' } );
			renderMailchimp();
		} )
		.on( 'click', '#sf-mc-auto', mcAutoMatch );

	/* ---------- Tabs ---------- */

	$( '.sf-tabs' ).on( 'click', '.nav-tab', function ( e ) {
		e.preventDefault();
		var tab = $( this ).data( 'tab' );
		$( '.sf-tabs .nav-tab' ).removeClass( 'nav-tab-active' );
		$( this ).addClass( 'nav-tab-active' );
		$( '.sf-tab-panel' ).attr( 'hidden', true ).filter( '[data-panel="' + tab + '"]' ).removeAttr( 'hidden' );
		if ( tab === 'mailchimp' ) {
			mcOpen();
		}
		if ( tab === 'notifications' ) {
			renderNotifications(); // refresh field list in tag dropdowns
		}
		if ( tab === 'settings' ) {
			renderReceiptOptions();
		}
		history.replaceState( null, '', '#' + tab );
	} );

	/* ---------- Unsaved-changes guard ---------- */

	var initial = null;
	$( '#sf-builder-form' ).on( 'submit', function () {
		sync();
		initial = null;
		$( window ).off( 'beforeunload' );
	} );
	$( window ).on( 'beforeunload', function () {
		if ( initial !== null && initial !== $data.val() ) {
			return true;
		}
	} );

	renderPalette();
	renderFields();
	renderSettings();
	renderNotifications();
	renderTagList();
	initial = $data.val();

	var hash = ( window.location.hash || '' ).replace( '#', '' );
	if ( hash ) {
		$( '.sf-tabs .nav-tab[data-tab="' + hash + '"]' ).trigger( 'click' );
	}
} )( jQuery );
