<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Controller\ErrorController;
use flight\Engine;
use flight\net\Response;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class ErrorControllerTest extends TestCase
{
    public function testServerErrorsDiscardPreviousOutputAndShowOnlyUserInstructions(): void
    {
        $app = new Engine();
        $response = new Response();
        $response->write('PRIVATE SQL password_hash /secret/path.php');
        $app->map('response', static function () use ($response): Response { return $response; });
        $twig = new Environment(new FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
        $app->map('render', static function (string $template) use ($twig, $response): void {
            $response->write($twig->render($template . '.twig', ['base_url' => '/shop/', 'csp_nonce' => 'nonce']));
        });
        (new ErrorController($app))->serverError();
        self::assertSame(500, $response->status());
        self::assertSame('no-store', $response->getHeader('Cache-Control'));
        self::assertStringNotContainsString('PRIVATE', $response->getBody());
        self::assertStringContainsString('Réessayez dans quelques instants.', $response->getBody());
        self::assertStringContainsString('href="/shop/"', $response->getBody());
    }
}
