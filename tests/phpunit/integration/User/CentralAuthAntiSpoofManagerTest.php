<?php

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Extension\CentralAuth\CentralAuthServices;
use MediaWiki\Extension\CentralAuth\User\CentralAuthAntiSpoofManager;
use MediaWiki\Extension\CentralAuth\User\CentralAuthSpoofUser;
use MediaWiki\Extension\CentralAuth\User\CentralAuthUser;
use MediaWiki\Status\Status;
use MediaWiki\User\User;
use Psr\Log\NullLogger;

/**
 * @covers \MediaWiki\Extension\CentralAuth\User\CentralAuthAntiSpoofManager
 * @group Database
 */
class CentralAuthAntiSpoofManagerTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->markTestSkippedIfExtensionNotLoaded( 'AntiSpoof' );
	}

	public function testConflictErrorDoesNotDiscloseHiddenUsers() {
		$users = [
			'VisibleUser' => CentralAuthUser::HIDDEN_LEVEL_NONE,
			'ListsHiddenUser' => CentralAuthUser::HIDDEN_LEVEL_LISTS,
			'SuppressedUser' => CentralAuthUser::HIDDEN_LEVEL_SUPPRESSED,
		];
		$id = 1001;
		foreach ( $users as $name => $hiddenLevel ) {
			$centralUser = new CentralAuthTestUser(
				$name,
				'GUP@ssword',
				[ 'gu_id' => $id++, 'gu_hidden_level' => $hiddenLevel ],
				[],
				false
			);
			$centralUser->save( $this->getDb() );
		}

		$spoofUser = $this->createMock( CentralAuthSpoofUser::class );
		$spoofUser->method( 'isLegal' )->willReturn( true );
		$spoofUser->method( 'getNormalized' )->willReturn( 'v1:normalized' );
		$spoofUser->method( 'getConflicts' )->willReturn( array_keys( $users ) );

		$manager = $this->getMockBuilder( CentralAuthAntiSpoofManager::class )
			->setConstructorArgs( [
				new ServiceOptions(
					CentralAuthAntiSpoofManager::CONSTRUCTOR_OPTIONS,
					$this->getServiceContainer()->getMainConfig()
				),
				new NullLogger(),
				$this->getServiceContainer()->getConnectionProvider(),
				CentralAuthServices::getDatabaseManager( $this->getServiceContainer() ),
			] )
			->onlyMethods( [ 'getSpoofUser' ] )
			->getMock();
		$manager->method( 'getSpoofUser' )->willReturn( $spoofUser );

		$status = $manager->testNewAccount(
			User::newFromName( 'NewUser' ), new User(), true, false
		);

		$this->assertStatusError( 'antispoof-conflict', $status );
		$text = Status::wrap( $status )->getMessage( false, false, 'en' )->plain();
		$this->assertStringContainsString( 'VisibleUser', $text );
		$this->assertStringContainsString( 'username hidden', $text );
		$this->assertStringNotContainsString( 'ListsHiddenUser', $text );
		$this->assertStringNotContainsString( 'SuppressedUser', $text );
	}
}
