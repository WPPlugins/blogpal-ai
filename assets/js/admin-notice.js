/**
 * BlogPal AI: make the core "dismiss" (X) button on the connect notice permanent.
 * WordPress only hides a dismissible notice for the current page load; this tells the
 * plugin to remember the dismissal for this user (same endpoint as the Dismiss link).
 */
( function () {
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '.blogpal-connect-notice .notice-dismiss' ) : null;
		if ( ! button ) {
			return;
		}
		var notice = button.closest( '.blogpal-connect-notice' );
		var url    = notice ? notice.getAttribute( 'data-dismiss-url' ) : '';
		if ( url && window.fetch ) {
			window.fetch( url, { credentials: 'same-origin', redirect: 'manual' } );
		}
	} );
} )();
