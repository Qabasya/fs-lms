<?php

declare(strict_types=1);

namespace Unit\Services\Person;

use Inc\Contracts\ClockInterface;
use Inc\Contracts\LogEventDispatcherInterface;
use Inc\Repositories\OptionsRepositories\ConsentDefinitionsRepository;
use Inc\Repositories\WPDBRepositories\ConsentRepository;
use Inc\Services\Person\ConsentService;
use PHPUnit\Framework\TestCase;

final class OfferReadTest extends TestCase {
	public function test_acknowledgement_uses_the_existing_offer_page(): void {
		$definitions = $this->createMock( ConsentDefinitionsRepository::class );
		$definitions->expects( self::exactly( 3 ) )->method( 'findByKey' )
			->with( 'public_offer' )->willReturn( array( 'page_id' => 991234 ) );
		$service = new ConsentService(
			$this->createStub( ConsentRepository::class ),
			$definitions,
			$this->createStub( ClockInterface::class ),
			$this->createStub( LogEventDispatcherInterface::class )
		);
		$GLOBALS['_fs_test_posts'][991234] = new \WP_Post( array( 'ID' => 991234, 'post_content' => 'Оферта' ) );
		try {
			$version = $service->getCurrentVersion( 'public_offer' );
			self::assertSame( $version, $service->getCurrentVersion( 'offer_read' ) );
			self::assertSame( 'Оферта', $service->getDocumentText( 'offer_read', $version ) );
			self::assertSame( 'Ознакомление с публичной офертой', $service->getDefinitionName( 'offer_read' ) );
		} finally {
			unset( $GLOBALS['_fs_test_posts'][991234] );
		}
	}
}
