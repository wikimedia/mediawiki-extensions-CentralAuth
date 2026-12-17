<?php
/**
 * @license GPL-2.0-or-later
 *
 * @file
 */

namespace MediaWiki\Extension\CentralAuth\Tests\Phpunit\Integration\Special;

use CentralAuthTestUser;
use MediaWiki\Block\DatabaseBlock;
use MediaWiki\Block\Restriction\PageRestriction;
use MediaWiki\Context\RequestContext;
use MediaWiki\DAO\WikiAwareEntity;
use MediaWiki\Extension\CentralAuth\CentralAuthServices;
use MediaWiki\Extension\CentralAuth\Config\CAMainConfigNames;
use MediaWiki\Extension\CentralAuth\Special\SpecialGlobalVanishRequest;
use MediaWiki\Extension\CentralAuth\User\CentralAuthUser;
use MediaWiki\JobQueue\IJobSpecification;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Integration\Block\DeferredBlockTestTrait;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use MediaWiki\User\User;
use MediaWiki\User\UserIdentityValue;
use Wikimedia\TestingAccessWrapper;

/**
 * @covers \MediaWiki\Extension\CentralAuth\Special\SpecialGlobalVanishRequest
 * @group Database
 */
class SpecialGlobalVanishRequestTest extends SpecialPageTestBase {

	use DeferredBlockTestTrait;

	private User $user;

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			CAMainConfigNames::CentralAuthEnableSul3 => false,
			CAMainConfigNames::CentralAuthBlockAppealWikidataIds => null,
			CAMainConfigNames::CentralAuthEnableGlobalRenameRequest => true,
		] );
		$this->enableDeferredBlocks();

		$testUser = $this->getMutableTestUser();
		CentralAuthTestUser::newFromTestUser( $testUser )->save( $this->getDb() );
		$this->user = $testUser->getUser();
		// Deferred blocks materialize only for the user of the main context
		RequestContext::getMain()->setUser( $this->user );
	}

	protected function newSpecialPage() {
		return $this->getServiceContainer()->getSpecialPageFactory()->getPage( 'GlobalVanishRequest' );
	}

	private function placeDeferredBlock( bool $sitewide ): DatabaseBlock {
		return $this->placeTestDeferredBlock(
			$this->user,
			$this->getTestSysop()->getAuthority(),
			[ 'isSitewide' => $sitewide ],
			$sitewide ? [] : [ new PageRestriction( 0, $this->getExistingTestPage()->getId() ) ]
		);
	}

	private function hasPendingRequest(): bool {
		return CentralAuthServices::getGlobalRenameRequestStore()
			->currentNameHasPendingRequest( $this->user->getName() );
	}

	public function testDeferredBlockNotMaterializedOnGet() {
		$block = $this->placeDeferredBlock( true );

		[ $html ] = $this->executeSpecialPage( '', new FauxRequest(), null, $this->user );

		$this->assertStringContainsString( '(globalvanishrequest-pretext', $html );
		$this->assertStringNotContainsString( '(globalvanishrequest-blocked-text', $html );
		$this->assertTrue( $this->isDeferred( $block ) );
	}

	public static function provideSitewide(): array {
		return [
			'sitewide' => [ true ],
			'partial' => [ false ],
		];
	}

	/**
	 * @dataProvider provideSitewide
	 */
	public function testDeferredBlockMaterializesOnPost( bool $sitewide ) {
		$block = $this->placeDeferredBlock( $sitewide );

		[ $html ] = $this->executeSpecialPage(
			'',
			new FauxRequest( [ 'reason' => 'test' ], true ),
			null,
			$this->user
		);

		$this->assertStringContainsString( '(globalvanishrequest-blocked-text', $html );
		$this->assertFalse( $this->isDeferred( $block ) );
		$this->assertFalse( $this->hasPendingRequest() );
	}

	public function testDeferredBlockOnOtherWikiPushesJob() {
		$otherWikiBlock = $this->createMock( DatabaseBlock::class );
		$otherWikiBlock->method( 'getWikiId' )->willReturn( 'otherwiki' );
		$otherWikiBlock->method( 'getId' )->with( 'otherwiki' )->willReturn( 5 );
		$otherWikiBlock->method( 'getTargetUserIdentity' )
			->willReturn( new UserIdentityValue( 7, $this->user->getName(), 'otherwiki' ) );

		$causer = $this->createMock( CentralAuthUser::class );
		$causer->method( 'getDeferredBlocks' )->willReturn( [
			(int)WikiAwareEntity::LOCAL => [],
			'otherwiki' => [ $otherWikiBlock ],
		] );

		$jobQueueGroup = $this->createMock( JobQueueGroup::class );
		$jobQueueGroup->expects( $this->once() )
			->method( 'lazyPush' )
			->with( $this->callback( static fn ( IJobSpecification $spec ) =>
				$spec->getType() === 'materializeDeferredBlock'
				&& $spec->getParams()['blockId'] === 5
				&& $spec->getParams()['targetUserId'] === 7
			) );
		$jobQueueGroupFactory = $this->createMock( JobQueueGroupFactory::class );
		$jobQueueGroupFactory->expects( $this->once() )
			->method( 'makeJobQueueGroup' )
			->with( 'otherwiki' )
			->willReturn( $jobQueueGroup );

		$services = $this->getServiceContainer();
		$specialPage = new SpecialGlobalVanishRequest(
			$services->getService( 'CentralAuth.GlobalRenameDenylist' ),
			CentralAuthServices::getGlobalRenameRequestStore(),
			$jobQueueGroupFactory,
			$services->getHttpRequestFactory(),
			$services->getUserIdentityLookup(),
			$services->getDeferredBlockMaterializer()
		);
		$specialPage->getContext()->setUser( $this->user );

		$this->assertSame(
			[ 'otherwiki' ],
			TestingAccessWrapper::newFromObject( $specialPage )->getWikiIdsWithDeferredBlocks( $causer )
		);
	}
}
