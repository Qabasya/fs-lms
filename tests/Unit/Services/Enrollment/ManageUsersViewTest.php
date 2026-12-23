<?php

declare( strict_types=1 );

namespace Unit\Services\Enrollment;

use Inc\DTO\Lead\LeadDTO;
use Inc\DTO\Person\UserDTO;
use Inc\Enums\Access\UserRole;
use Inc\Repositories\OptionsRepositories\SubjectRepository;
use Inc\Repositories\OptionsRepositories\UserRepository;
use Inc\Repositories\WPDBRepositories\GroupsRepository;
use Inc\Repositories\WPDBRepositories\LeadRepository;
use Inc\Services\Enrollment\Pages\ManageUsersView;
use Inc\Services\Security\PiiCryptoService;
use PHPUnit\Framework\TestCase;

final class ManageUsersViewTest extends TestCase {
	public function test_lead_projection_hides_ciphertext_and_url_query_and_clamps_page(): void {
		$repo = $this->createMock( LeadRepository::class );
		$repo->expects( self::once() )->method( 'count' )->with( array( 'verdict' => 'rejected' ) )->willReturn( 21 );
		$repo->expects( self::once() )->method( 'list' )->with( array( 'verdict' => 'rejected' ), 2, 20 )->willReturn( array( LeadDTO::fromArray( array(
			'id' => 3, 'verdict' => 'rejected', 'name_enc' => 'encrypted-name', 'phone_enc' => 'encrypted-phone', 'page_url' => 'https://example.test/landing/?secret=hidden', 'form_id' => 'form', 'captcha' => 'passed', 'mail_sent' => 0, 'received_at' => '2026-12-22 12:00:00',
		) ) ) );
		$repo->method( 'topSubnets' )->willReturn( array() );
		$crypto = $this->createStub( PiiCryptoService::class );
		$crypto->method( 'decrypt' )->willReturnMap( array( array( 'encrypted-name', 'Имя' ), array( 'encrypted-phone', '8 (911) 123-45-67' ) ) );
		$view = new ManageUsersView( $repo, $crypto, $this->createStub( GroupsRepository::class ), $this->createStub( SubjectRepository::class ), $this->createStub( UserRepository::class ) );
		$data = $view->leads( 9, array( 'lead_verdict' => 'rejected', 'lead_reason' => 'invalid' ) );
		self::assertSame( 2, $data['page'] );
		self::assertSame( 'Имя', $data['rows'][0]['name'] );
		self::assertSame( '+79111234567', $data['rows'][0]['phone'] );
		self::assertSame( '/landing/ (form)', $data['rows'][0]['path'] );
		self::assertTrue( $data['rows'][0]['mailFailed'] );
		self::assertStringNotContainsString( 'encrypted', json_encode( $data ) );
	}

	public function test_teachers_only_project_their_own_groups_and_names(): void {
		$users = $this->createMock( UserRepository::class );
		$users->expects( self::once() )->method( 'countByRole' )->with( UserRole::FSTeacher )->willReturn( 21 );
		$users->expects( self::once() )->method( 'pageByRole' )->with( UserRole::FSTeacher, 2, 20 )->willReturn( array(
			new UserDTO( 5, 'teacher@example.test', 'Учитель', UserRole::FSTeacher, array( 'secret' => 'private' ) ),
		) );
		$groups = $this->createMock( GroupsRepository::class );
		$groups->expects( self::once() )->method( 'findAll' )->willReturn( array(
			(object) array( 'teacher_id' => 5, 'subject_key' => 'math', 'name' => 'Группа 1' ),
			(object) array( 'teacher_id' => 6, 'subject_key' => 'math', 'name' => 'Чужая группа' ),
			(object) array( 'teacher_id' => 5, 'subject_key' => 'math', 'name' => 'Группа 2' ),
			(object) array( 'teacher_id' => 5, 'subject_key' => 'inf', 'name' => 'Группа 3' ),
		) );
		$subjects = $this->createMock( SubjectRepository::class );
		$subjects->expects( self::once() )->method( 'readAll' )->willReturn( array( (object) array( 'key' => 'math', 'name' => 'Математика' ) ) );
		$view = new ManageUsersView( $this->createStub( LeadRepository::class ), $this->createStub( PiiCryptoService::class ), $groups, $subjects, $users );
		$data = $view->teachers( 3 );
		self::assertSame( 2, $data['page'] );
		self::assertSame( array( array( 'id' => 5, 'name' => 'Учитель', 'email' => 'teacher@example.test', 'subjects' => array(
			array( 'name' => 'Математика', 'groups' => array( 'Группа 1', 'Группа 2' ) ),
			array( 'name' => 'inf', 'groups' => array( 'Группа 3' ) ),
		) ) ), $data['rows'] );
	}

}
