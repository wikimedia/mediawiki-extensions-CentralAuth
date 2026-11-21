/* eslint-disable mediawiki/no-storage, mediawiki/no-cookie -- Consistency with inline/anon-set.js */
( function () {
	// Are we already logged in?
	if ( mw.config.get( 'wgUserName' ) !== null ) {
		return;
	}

	// If we are on Special:UserLogin and logged out, login on the central domain has failed.
	// No point in trying autologin.
	if ( mw.config.get( 'wgCanonicalSpecialPageName' ) === 'Userlogin' ) {
		return;
	}

	// Do we already know we're logged out centrally?
	try {
		if ( +localStorage.getItem( 'CentralAuthAnon' ) > Date.now() ) {
			return;
		}
	} catch ( e ) {}

	// Optimisation: Avoid $.cookie() to reduce depencency cost for all pages.
	try {
		if ( /(^|; )CentralAuthAnon=1/.test( document.cookie ) ) {
			return;
		}
	} catch ( e ) {
		// If we can't read cookies, we can't write cookies either.
		// Don't even try autologin.
		return;
	}

	// Perform the actual logged-in check via a <script> tag.
	// The referenced URL will redirect a few times (HTTP 302) and then respond
	// with JavaScript code that completes the login.
	// The data comes from CentralAuthHooks::getCentralautologinJsData().
	const url = require( './data.json' ).startURL;
	if ( url ) {
		mw.loader.load( url );
	}
}() );
