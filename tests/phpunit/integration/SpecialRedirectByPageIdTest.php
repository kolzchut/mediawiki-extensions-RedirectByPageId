<?php
/**
 * @file
 * @license GPL-2.0-or-later
 */

namespace MediaWiki\Extension\RedirectByPageId\Tests\Integration;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\RedirectByPageId\SpecialRedirectByPageId;
use MediaWiki\Title\Title;
use SpecialPageTestBase;
use Wikimedia\TestingAccessWrapper;

/**
 * @group Database
 * @covers \MediaWiki\Extension\RedirectByPageId\SpecialRedirectByPageId
 */
class SpecialRedirectByPageIdTest extends SpecialPageTestBase {

	protected function newSpecialPage(): SpecialRedirectByPageId {
		return new SpecialRedirectByPageId(
			$this->getServiceContainer()->getTitleFactory()
		);
	}

	public function testResolvesExistingPageIdToItsTitle(): void {
		$page = $this->getExistingTestPage( 'RedirectByPageId target' );

		$title = $this->newSpecialPage()->getRedirect( (string)$page->getId() );

		$this->assertNotFalse( $title, 'A live page ID should resolve to a Title.' );
		$this->assertTrue(
			$page->getTitle()->equals( $title ),
			'Resolved Title should be the page that owns the ID.'
		);
	}

	/**
	 * @dataProvider provideInvalidSubpages
	 */
	public function testGetRedirectRejectsInvalidSubpages( ?string $subpage ): void {
		$this->assertFalse( $this->newSpecialPage()->getRedirect( $subpage ) );
	}

	public static function provideInvalidSubpages(): array {
		return [
			'null' => [ null ],
			'empty string' => [ '' ],
			'zero' => [ '0' ],
			'non-numeric' => [ 'Foobar' ],
			'mixed digits/letters' => [ '12x' ],
		];
	}

	public function testGetRedirectReturnsFalseForUnknownId(): void {
		// An ID extremely unlikely to exist in the freshly cloned test DB.
		$this->assertFalse( $this->newSpecialPage()->getRedirect( '999999999' ) );
	}

	/**
	 * The shipped default, read from extension.json itself. The sites override
	 * it (both set 301), so asserting the default through the live config
	 * would test the site's settings, not the extension.
	 */
	public function testShippedDefaultStatusIsTemporary(): void {
		$manifest = json_decode(
			file_get_contents( dirname( __DIR__, 3 ) . '/extension.json' ),
			true
		);

		$this->assertSame( 302, $manifest['config']['RedirectByPageIdStatusCode']['value'] );
	}

	public function testRedirectsToCanonicalUrlWithTemporaryStatusWhenConfigured(): void {
		// Set what is asserted: a site's own setting (main and teen both use
		// 301) must not decide whether this test passes.
		$this->overrideConfigValue( 'RedirectByPageIdStatusCode', 302 );
		$page = $this->getExistingTestPage( 'RedirectByPageId target' );

		[ , $response ] = $this->executeSpecialPage( (string)$page->getId() );

		$location = $response->getHeader( 'Location' );
		$this->assertSame(
			$page->getTitle()->getFullUrlForRedirect(),
			$location,
			'Must redirect to the canonical article URL.'
		);
		$this->assertStringNotContainsString(
			'curid=',
			(string)$location,
			'Must not redirect to an index.php?curid= URL (the core behaviour we replace).'
		);
		// 302 is emitted implicitly: OutputPage only sets an explicit status
		// header for 301/303, so a temporary redirect leaves the response
		// status unset (null). A 302 setting that came out as 301 would
		// surface here.
		$this->assertNull( $response->getStatusCode() );
	}

	public function testPermanentRedirectWhenConfigured(): void {
		$this->overrideConfigValue( 'RedirectByPageIdStatusCode', 301 );
		$page = $this->getExistingTestPage( 'RedirectByPageId target' );

		[ , $response ] = $this->executeSpecialPage( (string)$page->getId() );

		$this->assertSame( 301, $response->getStatusCode() );
		$this->assertSame(
			$page->getTitle()->getFullUrlForRedirect(),
			$response->getHeader( 'Location' )
		);
	}

	/**
	 * @dataProvider provideStatusCodes
	 */
	public function testRedirectStatusCodeIsValidated( $configured, string $expected ): void {
		$this->overrideConfigValue( 'RedirectByPageIdStatusCode', $configured );

		$wrapper = TestingAccessWrapper::newFromObject( $this->newSpecialPage() );

		$this->assertSame( $expected, $wrapper->redirectStatusCode() );
	}

	public static function provideStatusCodes(): array {
		return [
			'permanent 301 honoured' => [ 301, '301' ],
			'temporary 302 honoured' => [ 302, '302' ],
			'numeric string honoured' => [ '301', '301' ],
			'unsupported 303 falls back' => [ 303, '302' ],
			'unsupported 308 falls back' => [ 308, '302' ],
			'non-numeric falls back' => [ 'nonsense', '302' ],
			'zero falls back' => [ 0, '302' ],
		];
	}

	public function testUnknownIdShowsNotFoundInsteadOfRedirecting(): void {
		[ $html, $response ] = $this->executeSpecialPage( '999999999' );

		$this->assertNull( $response->getHeader( 'Location' ), 'Must not redirect.' );
		// Pages render in qqx here, so messages appear as their keys.
		$this->assertStringContainsString( 'redirectbypageid-notfound', $html );
	}

	/**
	 * Refuse 'read' on one title to everyone outside the sysop group, through
	 * the hook Lockdown enforces its namespace restrictions with.
	 */
	private function restrictReading( Title $restricted ): void {
		$userGroupManager = $this->getServiceContainer()->getUserGroupManager();
		$this->setTemporaryHook(
			'getUserPermissionsErrors',
			static function ( $title, $user, $action, &$result ) use ( $restricted, $userGroupManager ) {
				if ( $action === 'read'
					&& $title->equals( $restricted )
					&& !in_array( 'sysop', $userGroupManager->getUserEffectiveGroups( $user ), true )
				) {
					$result = [ 'badaccess-group0' ];
					return false;
				}
				return true;
			}
		);
	}

	/**
	 * Run the special page as an anonymous visitor.
	 *
	 * @param string $subpage
	 * @return array [ HTML body, HTTP status set on the output, Location header ]
	 */
	private function executeAnonymously( string $subpage ): array {
		$context = new RequestContext();
		$context->setTitle( $this->newSpecialPage()->getPageTitle( $subpage ) );
		$context->setAuthority( $this->getServiceContainer()->getUserFactory()->newAnonymous() );
		$context->setLanguage( 'qqx' );
		$special = $this->newSpecialPage();
		$special->setContext( $context );

		$special->execute( $subpage );

		$out = $context->getOutput();
		return [
			$out->getHTML(),
			TestingAccessWrapper::newFromObject( $out )->mStatusCode,
			$out->getRedirect(),
		];
	}

	public function testGetRedirectReturnsFalseForPageTheVisitorCannotRead(): void {
		$page = $this->getExistingTestPage( 'RedirectByPageId restricted' );
		$this->restrictReading( $page->getTitle() );

		$special = $this->newSpecialPage();
		$context = new RequestContext();
		$context->setAuthority( $this->getServiceContainer()->getUserFactory()->newAnonymous() );
		$special->setContext( $context );

		$this->assertFalse( $special->getRedirect( (string)$page->getId() ) );
	}

	public function testUnreadablePageAnswersExactlyAsAnUnknownId(): void {
		$page = $this->getExistingTestPage( 'RedirectByPageId restricted' );
		$this->restrictReading( $page->getTitle() );

		[ $restrictedHtml, $restrictedStatus, $restrictedRedirect ] =
			$this->executeAnonymously( (string)$page->getId() );
		[ $unknownHtml, $unknownStatus, $unknownRedirect ] =
			$this->executeAnonymously( '999999999' );

		$this->assertSame( '', $restrictedRedirect, 'Must not redirect.' );
		$this->assertSame( $unknownRedirect, $restrictedRedirect );
		$this->assertSame( 404, $restrictedStatus );
		$this->assertSame( $unknownStatus, $restrictedStatus );
		$this->assertSame( $unknownHtml, $restrictedHtml );
		$this->assertStringNotContainsString( 'RedirectByPageId restricted', $restrictedHtml );
		$this->assertStringNotContainsString( 'RedirectByPageId_restricted', $restrictedHtml );
	}

	public function testRestrictedPageStillRedirectsAVisitorWhoMayReadIt(): void {
		$page = $this->getExistingTestPage( 'RedirectByPageId restricted' );
		$this->restrictReading( $page->getTitle() );

		[ , $response ] = $this->executeSpecialPage(
			(string)$page->getId(), null, null, $this->getTestSysop()->getAuthority()
		);

		$this->assertSame(
			$page->getTitle()->getFullUrlForRedirect(),
			$response->getHeader( 'Location' )
		);
	}
}
