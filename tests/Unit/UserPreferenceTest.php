<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Model\UserPreference;
use flight\database\SimplePdo;
use PHPUnit\Framework\TestCase;
use Tests\Support\ArchiveFixture;

class UserPreferenceTest extends TestCase
{
    /** @var SimplePdo */
    private $db;

    protected function setUp(): void
    {
        $this->db = ArchiveFixture::database();
    }

    public function testMissingPreferencesFallBackToDocumentedDefaults(): void
    {
        self::assertNull((new UserPreference($this->db))->findByUserId(3));
        self::assertSame(
            ['language' => 'fr', 'notifications_enabled' => 1],
            UserPreference::defaults()
        );
    }

    public function testPreferencesAreStoredServerSideAndReadBackByAnotherInstance(): void
    {
        (new UserPreference($this->db))->copyFrom([
            'user_id' => 3,
            'language' => 'en',
            'notifications_enabled' => 0,
        ])->save();

        $loaded = (new UserPreference($this->db))->findByUserId(3);
        self::assertNotNull($loaded);
        self::assertSame('en', $loaded->language());
        self::assertFalse($loaded->notificationsEnabled());
        self::assertNotSame('', $loaded->created_at);
        self::assertNotSame('', $loaded->updated_at);
    }

    public function testAnAccountCannotOwnTwoPreferenceRows(): void
    {
        (new UserPreference($this->db))->copyFrom(['user_id' => 3])->save();

        $this->expectException(\PDOException::class);
        (new UserPreference($this->db))->copyFrom(['user_id' => 3])->save();
    }

    public function testUnexpectedLanguageFallsBackToFrenchAndNotificationsAreBoolean(): void
    {
        $preference = new UserPreference($this->db);
        $preference->language = 'de';
        $preference->notifications_enabled = 1;
        self::assertSame('fr', $preference->language());
        self::assertTrue($preference->notificationsEnabled());

        $preference->notifications_enabled = 0;
        self::assertFalse($preference->notificationsEnabled());
    }
    public function testInvalidLanguagePreservesNotificationsOutsideTheErrorMessages(): void
    {
        $app = new \flight\Engine();
        $response = new \flight\net\Response();
        $app->map('response', static function () use ($response) { return $response; });
        $request = new \stdClass();
        $request->data = new \flight\util\Collection(['language' => 'invalid', 'notifications' => '0']);
        $app->map('request', static function () use ($request) { return $request; });
        $rendered = [];
        $app->map('render', static function (string $template, array $data) use (&$rendered): void { $rendered = $data; });
        $session = $this->createMock(\flight\Session::class);
        $session->method('get')->with('user_id')->willReturn(3);
        $controller = new \App\Controller\PreferencesController($app, $this->db, $session, new \App\Utils\Config([]));
        $controller->save();
        self::assertSame(422, $response->status());
        self::assertSame(['language' => 'preferences.error.language'], $rendered['errors']);
        self::assertFalse($rendered['notifications']);
        self::assertNull((new UserPreference($this->db))->findByUserId(3));
    }

}
