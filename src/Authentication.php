<?php

namespace WEEEOpen\Crauto;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols
require_once __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';

use Jumbojett\OpenIDConnectClient;
use Jumbojett\OpenIDConnectClientException;
use LogicException;
use ReflectionException;
use ReflectionMethod;
use stdClass;
use function Jumbojett\base64url_decode;

class Authentication
{
	private static $loggedIn = null;

	/**
	 * Users are required to log in to access this page. If they are not, execution stops and user is redirected to
	 * login page.
	 */
	public static function requireLogin()
	{
		$loggedIn = self::isLoggedIn();
		if (!$loggedIn) {
			self::redirectToLogin();
		}
	}

	/**
	 * Check that an user is logged correctly (i.e. valid id token). If the token is invalid, a refresh is attempted.
	 * If that fails too or there's no refresh token, then the user is not logged in.
	 *
	 * @return bool True if logged in, false if some action is needed to log in
	 */
	public static function isLoggedIn(): bool
	{
		if (self::$loggedIn === null) {
			self::$loggedIn = self::isLoggedInInternal();
		}

		return self::$loggedIn;
	}

	private static function isLoggedInInternal(): bool
	{
		if (session_status() === PHP_SESSION_NONE) {
			session_start();
		}

		if (!isset($_SESSION['expires'])) {
			return false;
		}

		if (CRAUTO_DEBUG_ALWAYS_REFRESH || self::idTokenExpired((int) $_SESSION['expires'])) {
			try {
				return self::performRefresh();
			} catch (LogicException | AuthenticationException $e) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Perform authentication. This stops script execution due to redirects.
	 *
	 * @throws OpenIDConnectClientException
	 */
	public static function authenticate()
	{
		if (session_status() === PHP_SESSION_NONE) {
			session_start();
		}

		if (TEST_MODE) {
			error_log('TEST_MODE, faking authentication');
			switch (TEST_MODE_SSO) {
				case 1:
				default:
					$_SESSION['uid'] = 'test.administrator';
					$_SESSION['id'] = 'fake:example:68048769-c06d-4873-adf6-dbfa6b0afcd3';
					$_SESSION['cn'] = 'Test Administrator';
					$_SESSION['groups'] = ['HR'];
					$_SESSION['expires'] = PHP_INT_MAX;
					$_SESSION['refresh_token'] = 'refresh_token';
					$_SESSION['id_token'] = 'id_token';
					break;
				case 2:
					$_SESSION['uid'] = 'alice';
					$_SESSION['id'] = 'fake:example:9e071e1e-d0dd-4d58-9ac2-087ea0b41e97';
					$_SESSION['cn'] = 'Alice Test';
					$_SESSION['groups'] = ['Cloud', 'Gente', 'Riparatori'];
					$_SESSION['expires'] = PHP_INT_MAX;
					$_SESSION['refresh_token'] = 'refresh_token';
					$_SESSION['id_token'] = 'id_token';
					break;
				case 3:
					$_SESSION['uid'] = 'brodino';
					$_SESSION['id'] = 'fake:example:c476f0de-e554-439e-af4f-35c8bed02b9b';
					$_SESSION['cn'] = 'Bro Dino';
					$_SESSION['groups'] = ['Admin', 'Gente'];
					$_SESSION['expires'] = PHP_INT_MAX;
					$_SESSION['refresh_token'] = 'refresh_token';
					$_SESSION['id_token'] = 'id_token';
					break;
			}
		} else {
			$oidc = self::getOidc();
			//$oidc->setCertPath('/path/to/my.cert');
			$oidc->setRedirectURL(CRAUTO_URL . '/login.php');
			$oidc->addScope(['openid', 'profile']);
			$oidc->authenticate();
			self::setAttributes($oidc);
		}

		self::returnToPreviousPage();
	}

	/**
	 * Redirect to SSO server and log out. This stops script execution.
	 */
	public static function signOut()
	{
		if (session_status() === PHP_SESSION_NONE) {
			session_start();
		}

		$oidc = self::getOidc();
		$token = $_SESSION['id_token'];
		session_destroy();

		if (TEST_MODE) {
			error_log('TEST_MODE, no need to log out');
		} else {
			$oidc->signOut($token, CRAUTO_URL . '/logout_done.php');
		}
		exit;
	}

	/**
	 * @param int $expires timestamp from the "exp" claim
	 *
	 * @return bool True if id token is expired, false otherwise
	 */
	private static function idTokenExpired(int $expires): bool
	{
		return $expires <= time();
	}

	/**
	 * Redirect to login page and stop execution.
	 */
	private static function redirectToLogin()
	{
		$_SESSION['redirect_after_login'] = $_SERVER['REQUEST_URI'];
		http_response_code(303);
		header("Location: /login.php");
		exit();
	}

	/**
	 * Perform refresh, using the refresh token stored in session
	 *
	 * @return bool If execution can continue or not (in case a redirect header has been set)
	 * @throws AuthenticationException
	 */
	private static function performRefresh(): bool
	{
		if (!isset($_SESSION['refresh_token'])) {
			throw new LogicException('No refresh token available');
		}

		$oidc = self::getOidc(true);
		$json = $oidc->refreshToken($_SESSION['refresh_token']);

		if (isset($json->error)) {
			throw new AuthenticationException($json->error_description ?? $json->error);
		}

		if (!isset($json->id_token)) {
			throw new AuthenticationException('No id token in refresh token response');
		}

		try {
			// Validate the ID token signature
			$valid = $oidc->verifyJWTsignature($json->id_token);
			if (!$valid) {
				throw new AuthenticationException('Invalid JWT signature');
			}
		} catch (OpenIDConnectClientException $e) {
			throw new AuthenticationException('OpenIDConnectClientException: ' . $e->getMessage());
		}

		// Now decode the claims
		// decodeJWT() does exactly this
		$segments = explode('.', $json->id_token);
		if (count($segments) !== 3) {
			throw new AuthenticationException('Malformed id_token');
		}
		$claims = json_decode(base64url_decode($segments[1]));
		if (!is_object($claims)) {
			throw new AuthenticationException('Unable to decode id_token claims');
		}

		$expectedIssuer = $oidc->getIssuer();
		if (!isset($claims->iss) || $claims->iss !== $expectedIssuer) {
			throw new AuthenticationException('Invalid issuer in refreshed id_token');
		}

		$auds = isset($claims->aud) ? (array) $claims->aud : [];
		if (!in_array($oidc->getClientID(), $auds, true)) {
			throw new AuthenticationException('Invalid audience in refreshed id_token');
		}

		if (!isset($claims->sub) || !isset($_SESSION['id']) || $claims->sub !== $_SESSION['id']) {
			throw new AuthenticationException('Subject mismatch in refreshed id_token');
		}

		if (!isset($claims->exp) || !is_int($claims->exp) || $claims->exp <= time()) {
			throw new AuthenticationException('Refreshed id_token is expired');
		}

		if (isset($claims->nbf) && (!is_int($claims->nbf) || $claims->nbf > time())) {
			throw new AuthenticationException('Refreshed id_token is not yet valid');
		}

		self::setAttributes($oidc, $claims, $json->id_token);

		return true;
	}

	private static function returnToPreviousPage()
	{
		// Comes from $_SERVER['REQUEST_URI'] which is already url encoded
		$location = $_SESSION['redirect_after_login'] ?? '/';
		http_response_code(303);
		header("Location: $location");
		unset($_SESSION['redirect_after_login']);
	}

	/**
	 * @param bool $refresh
	 *
	 * @return OpenIDConnectClient|OpenIDConnectRefreshClient
	 */
	private static function getOidc(bool $refresh = false)
	{
		require_once '..' . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.php';

		if ($refresh) {
			$oidc = new OpenIDConnectRefreshClient(CRAUTO_OIDC_ISSUER, CRAUTO_OIDC_CLIENT_KEY, CRAUTO_OIDC_CLIENT_SECRET);
		} else {
			$oidc = new OpenIDConnectClient(CRAUTO_OIDC_ISSUER, CRAUTO_OIDC_CLIENT_KEY, CRAUTO_OIDC_CLIENT_SECRET);
		}
		$oidc->addScope(['openid', 'profile']);
		$oidc->setVerifyHost(VERIFY_CERTIFICATES);
		$oidc->setVerifyPeer(VERIFY_CERTIFICATES);

		return $oidc;
	}

	private static function setAttributes(OpenIDConnectClient $oidc, $claims = null, ?string $idt = null)
	{
		if ($claims) {
			// Convert array (or stdObj) to stdObj.
			$claims = (object) $claims;
		} else {
			/** @noinspection PhpRedundantOptionalArgumentInspection */
			$claims = $oidc->getVerifiedClaims(null);
		}
		/** @var stdClass $claims */

		$uid = $claims->preferred_username;
		$id = $claims->sub;
		$cn = $claims->name;
		// WSO2 IS works as-is, for Keycloak go to clients > crauto > mappers > add builtin > groups
		$groups = $claims->groups;
		$exp = $claims->exp;
		$refresh_token = $oidc->getRefreshToken();
		$id_token = $idt ?? $oidc->getIdToken();

		$ldap = new Ldap(
			CRAUTO_LDAP_URL,
			CRAUTO_LDAP_BIND_DN,
			CRAUTO_LDAP_PASSWORD,
			CRAUTO_LDAP_USERS_DN,
			CRAUTO_LDAP_GROUPS_DN,
			CRAUTO_LDAP_STARTTLS
		);

		$_SESSION['uid'] = $uid;
		$_SESSION['id'] = $id;
		$_SESSION['cn'] = $cn;
		$_SESSION['groups'] = $groups;
		$_SESSION['expires'] = $exp;

		// No new refresh token? We'll try the old one next time, the worst that could happen is that the server
		// rejects it
		$_SESSION['refresh_token'] = $refresh_token ?? $_SESSION['refresh_token'];
		$_SESSION['id_token'] = $id_token;
	}

//	/**
//	 * Split claimed groups into an array
//	 *
//	 * @param string $groups String returned by the OIDC library, e.g. "internal/everyone,HR,admin"
//	 *
//	 * @return string[] Groups, key and value are both the group name
//	 */
//	public static function splitGroups(?string $groups): array {
//		if($groups === null) {
//			return [];
//		}
//		$groups = explode(',', $groups);
//		return array_combine($groups, $groups); // a hashmap
//	}

	/**
	 * Check whether a user is an "admin" or not (part of HR group or not)
	 *
	 * @return bool
	 */
	public static function isAdmin(): bool
	{
		// For WSO2 IS:
		//$groups = Authentication::splitGroups($_SESSION['groups']);
		//return isset($groups['HR']);
		// For Keycloak:
		$groups = $_SESSION['groups'];
		return in_array('HR', $groups);
	}
}
