<?php

namespace MediaWiki\Extension\CentralAuth\Hooks\Handlers;

use MediaWiki\Extension\CentralAuth\CentralAuthRedirectingPrimaryAuthenticationProvider;
use MediaWiki\Extension\CentralAuth\CentralAuthTokenManager;
use MediaWiki\Extension\CentralAuth\SharedDomainUtils;
use MediaWiki\Request\WebRequest;
use MediaWiki\ResourceLoader\ClientHtml;
use MediaWiki\SpecialPage\Hook\SpecialPageBeforeExecuteHook;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Specials\Helpers\LoginHelper;

/**
 * Handles some special behavior on Special:UserLogin and Special:CreateAccount:
 * - redirect from CreateAccount to UserLogin for SUL3 local leg (since SUL3 signup is
 *   a central signup + a local login)
 * - copy client preferences cookie after switching from local domain to central domain
 */
class SpecialPageBeforeExecuteHookHandler implements SpecialPageBeforeExecuteHook {

	public function __construct(
		private readonly CentralAuthTokenManager $tokenManager,
		private readonly SharedDomainUtils $sharedDomainUtils,
	) {
	}

	/**
	 * @inheritDoc
	 * @see SpecialCentralAutoLogin
	 * @see SharedDomainHookHandler::onSpecialPageBeforeExecute()
	 */
	public function onSpecialPageBeforeExecute( $special, $subPage ) {
		$request = $special->getRequest();

		// default assumption is that we're not doing SUL3
		$isSul3Enabled = false;
		if ( !$this->sharedDomainUtils->isSharedDomain()
			&& ( $special->getName() === 'CreateAccount' || $special->getName() === 'Userlogin' )
		) {
			$isSul3Enabled = $this->sharedDomainUtils->isSul3Enabled( $request );
		}

		// In SUL3 mode, account creation is seen locally as a login, so redirect
		// there. The 'sul3-action' flag will ensure that the user ends up on the
		// account creation page once on the central domain.
		if ( $special->getName() === 'CreateAccount'
			&& $isSul3Enabled
			&& !$this->sharedDomainUtils->isSharedDomain()
			// The isNamed() case is handled in SharedDomainHookHandler::onSpecialPageBeforeExecute()
			&& !$special->getUser()->isNamed()
		) {
			$params = [
				'sul3-action' => 'signup',
				// support existing warning messages from anon actions that redirect to auth pages (T416057)
				'error' => $request->getRawVal( 'error' ),
				'warning' => $request->getRawVal( 'warning' ),
				'notice' => $request->getRawVal( 'notice' ),
				// replicate the non-hook part of LoginSignupSpecialPage::getPreservedParams()
				// (except HTTP login which is not supported in CentralAuth)
				'alwaysShowLogin' => '1',
			];
			$loginHelper = new LoginHelper( $special->getContext() );
			$params = $loginHelper->getPreservedParams( [ 'params' => $params ] );

			$localLoginUrl = SpecialPage::getTitleFor( 'Userlogin' )->getLocalURL();
			$url = wfAppendQuery( $localLoginUrl, $params );
			$special->getOutput()->redirect( $url );
			return false;
		}

		if ( $special->getUser()->isAnon() && $this->sharedDomainUtils->isSharedDomain() ) {
			$this->setClientPreferences( $request );
		}

		return true;
	}

	/**
	 * When anonymous clients set their preferences, these preferences
	 * should be memorized and applied onto the shared domain during
	 * authentication to retain browsing experience across domains.
	 *
	 * For example when anon users set their theme to dark mode, it
	 * should be applied to the shared domain and render in dark mode.
	 *
	 * @see ClientHtml::CLIENT_PREFS_COOKIE_NAME
	 */
	private function setClientPreferences( WebRequest $request ): void {
		$token = $request->getRawVal( 'centralauthLoginToken' );

		// A user can try to fake a request to the shared domain without a
		// centralauthLoginToken. Don't try to do anything, they can apply
		// preferences manually on the interface there if they desire.
		if ( !$token ) {
			return;
		}

		$inputData = $this->tokenManager->detokenize(
			$token,
			CentralAuthRedirectingPrimaryAuthenticationProvider::START_TOKEN_KEY_PREFIX
		);

		// T395957 - If we have valid input data but no client preferences
		// set in the data, is let's just return and use the default preference
		// on this domain. This happened when users were about the login in
		// between train deploys and the `clientPref` parameter was unset. So
		// to protect against this, let's check to make sure we have preferences
		// to apply before we even attempt to apply them.
		if ( !$inputData || !isset( $inputData['clientPref'] ) ) {
			// No valid input data will be bad if we find ourselves here during
			// an actual authentication flow and the user's preferences is not
			// applied. In the worse case, let's just default to whatever mode
			// was already used previously by this client or whatever we have on
			// the shared domain for this client.
			return;
		}

		if ( $inputData['clientPref'] ) {
			$cookieName = ClientHtml::CLIENT_PREFS_COOKIE_NAME;
			$request->response()->setCookie(
				$cookieName,
				$inputData['clientPref'],
				0,
				[ 'httpOnly' => false ]
			);
		}
	}
}
