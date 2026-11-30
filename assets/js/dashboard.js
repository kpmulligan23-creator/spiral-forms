/* Spiral Forms dashboard widget: switch the date range without reloading the page. */
( function () {
	document.addEventListener( 'change', function ( e ) {
		if ( ! e.target || 'sf-dash-range' !== e.target.id || ! window.spiralFormsDash ) {
			return;
		}
		var box = document.getElementById( 'sf-dash' );
		var body = new FormData();
		body.append( 'action', 'spiral_forms_dashboard' );
		body.append( 'nonce', spiralFormsDash.nonce );
		body.append( 'days', e.target.value );
		box.classList.add( 'is-loading' );
		fetch( spiralFormsDash.ajax, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( res ) {
				if ( res && res.success ) {
					box.innerHTML = res.data.html;
				}
			} )
			.finally( function () { box.classList.remove( 'is-loading' ); } );
	} );
} )();
