<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\OrderWorkflow;
use App\Utils\Permissions;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * Renders every page with strict variables so a Twig syntax error or a
 * missing variable fails the suite instead of the browser.
 */
class ViewsTest extends TestCase
{
    /** @var Environment */
    private $twig;

    protected function setUp(): void
    {
        $this->twig = new Environment(new FilesystemLoader(__DIR__ . '/../../app/views'), ['strict_variables' => true]);
    }

    /** @return array<string, mixed> */
    private function context(string $role = 'manager'): array
    {
        return [
            'base_url' => '/', 'csp_nonce' => 'nonce', 'authenticated' => $role !== 'guest',
            'permissions' => (new Permissions())->forRole($role), 'logout_csrf' => 't', 'form_csrf' => 't',
            'current_user' => $role !== 'guest' ? ['name' => 'Hery Rakoto', 'role' => $role] : null,
        ];
    }

    public function testEveryPageRendersInsideTheAppShell(): void
    {
        $client = ['id' => 7, 'name' => 'Fanja', 'email' => 'f@mail.mg', 'phone' => null, 'address' => null, 'created_at' => '2026-12-01 10:00:00'];
        $product = ['id' => 3, 'name' => 'Cahier', 'category_id' => 1, 'category_name' => 'Cahiers', 'description' => null, 'price' => 500, 'stock' => 4, 'created_at' => null];
        $pages = [
            'clients/index.twig' => ['clients' => [$client + ['order_count' => 2]], 'total' => 11, 'page' => 2, 'totalPages' => 2, 'first' => 11, 'last' => 11,
                'q' => '', 'sort' => 'name', 'direction' => 'asc'],
            'clients/show.twig' => ['client' => $client],
            'clients/form.twig' => ['client' => $client, 'errors' => [], 'mode' => 'edit'],
            'clients/delete.twig' => ['client' => $client],
            'products/index.twig' => [
                'products' => [$product], 'total' => 1, 'page' => 1, 'totalPages' => 1,
                'q' => '', 'categories' => [['id' => 1, 'name' => 'Cahiers']],
                'category_id' => null, 'sort' => 'id', 'direction' => 'desc',
            ],
            'products/show.twig' => ['product' => $product],
            'products/form.twig' => ['product' => $product, 'categories' => [['id' => 1, 'name' => 'Cahiers']], 'errors' => ['price' => 'Le prix est obligatoire.'], 'mode' => 'create'],
            'orders/index.twig' => ['orders' => [], 'total' => 0, 'status_labels' => OrderWorkflow::LABELS,
                'status' => null, 'date_from' => null, 'date_to' => null, 'q' => '', 'sort' => 'ordered_at', 'direction' => 'desc'],
            'auth/account.twig' => ['name' => 'Hery', 'email' => 'hery@papeterie.mg'],
            'auth/verify_email.twig' => ['email' => 'hery@example.com', 'csrf_token' => 'token', 'email_verified' => false, 'notice' => '', 'error' => ''],
            'auth/confirm_email.twig' => ['token' => str_repeat('a', 64), 'csrf_token' => 'token', 'valid_token' => true, 'error' => '', 'confirmed' => false],
            'errors/not_found.twig' => ['message' => 'Le client n° 9999 n’existe pas.', 'back_path' => 'clients', 'back_label' => 'Retour', 'section' => 'clients'],
            'welcome.twig' => [],
            'hello.twig' => ['name' => 'Hery'],
        ];
        foreach ($pages as $template => $data) {
            $html = $this->twig->render($template, $this->context() + $data);
            self::assertStringContainsString('class="app-sidebar"', $html, $template);
            self::assertStringContainsString('href="/css/app.css"', $html, $template);
            self::assertStringContainsString('Hery Rakoto', $html, $template);
            self::assertStringNotContainsString(' style="', $html, $template . ' uses inline styles blocked by the CSP');
        }
    }

    public function testBreadcrumbsAndCancelLinksKeepTheFilteredList(): void
    {
        $html = $this->twig->render('clients/form.twig', $this->context() + [
            'client' => ['id' => 1, 'name' => 'Rasoa'], 'errors' => [], 'mode' => 'edit',
            'return_path' => 'clients?q=Rasoa&sort=name&page=2', 'return_url' => '/clients?q=Rasoa&sort=name&page=2',
        ]);
        self::assertStringContainsString('aria-label="Fil d’Ariane"', $html);
        self::assertStringContainsString('aria-current="page">Modifier le client', $html);
        self::assertStringContainsString('href="/clients?q=Rasoa&amp;sort=name&amp;page=2">Annuler', $html);
        self::assertStringContainsString('name="return_to" value="clients?q=Rasoa&amp;sort=name&amp;page=2"', $html);
    }

    public function testActiveNavigationFollowsTheSection(): void
    {
        $expected = [
            'clients/form.twig' => 'Clients', 'products/show.twig' => 'Produits',
            'orders/index.twig' => 'Commandes', 'welcome.twig' => 'Tableau de bord',
        ];
        $data = ['client' => ['id' => 1, 'name' => 'A'], 'errors' => [], 'mode' => 'create',
            'product' => ['id' => 1, 'name' => 'P', 'category_name' => null, 'description' => null, 'price' => 1, 'stock' => 1, 'created_at' => null],
            'orders' => [], 'total' => 0, 'status_labels' => OrderWorkflow::LABELS,
            'status' => null, 'date_from' => null, 'date_to' => null, 'q' => '', 'sort' => 'ordered_at', 'direction' => 'desc'];
        foreach ($expected as $template => $label) {
            $html = $this->twig->render($template, $this->context() + $data);
            self::assertSame(1, substr_count($html, 'class="active"'), $template);
            self::assertStringContainsString('class="active" aria-current="page">' . $label . '<', $html, $template);
        }
    }

    public function testProfileFormsShowAccessibleErrorsAndKeepOnlyNonSecretInput(): void
    {
        $html = $this->twig->render('auth/account.twig', $this->context() + [
            'name' => '<b>Alice</b>', 'email' => 'bad@example.com', 'csrf_token' => 'profile-token',
            'profile_errors' => ['email' => 'Adresse déjà utilisée.'],
            'password_errors' => ['current_password' => 'Mot de passe actuel incorrect.', 'password' => 'Trop court.'],
        ]);
        self::assertStringContainsString('action="/compte"', $html);
        self::assertStringContainsString('action="/compte/mot-de-passe"', $html);
        self::assertSame(2, substr_count($html, 'value="profile-token"'));
        self::assertStringContainsString('value="&lt;b&gt;Alice&lt;/b&gt;"', $html);
        self::assertStringContainsString('value="bad@example.com"', $html);
        self::assertStringContainsString('aria-describedby="profile-email-error"', $html);
        self::assertStringContainsString('aria-describedby="current-password-error"', $html);
        self::assertSame(3, substr_count($html, 'aria-invalid="true"'));
        self::assertStringNotContainsString('name="role"', $html);
        self::assertStringContainsString('src="/js/profile.js" nonce="nonce" defer', $html);
        preg_match_all('/<input[^>]+type="password"[^>]*>/', $html, $matches);
        self::assertCount(4, $matches[0]);
        foreach ($matches[0] as $input) self::assertStringNotContainsString('value=', $input);
    }

    public function testEmailVerificationViewsRenderSuccessErrorsAndUnverifiedProfile(): void
    {
        $html = $this->twig->render('auth/confirm_email.twig', $this->context('guest') + ['confirmed' => true]);
        self::assertStringContainsString('Votre adresse e-mail est vérifiée', $html);
        self::assertStringContainsString('href="/connexion"', $html);
        $html = $this->twig->render('auth/confirm_email.twig', $this->context('guest') + ['confirmed' => false, 'valid_token' => false, 'error' => 'Lien <invalide>']);
        self::assertStringContainsString('Lien &lt;invalide&gt;', $html);
        self::assertStringNotContainsString('Confirmer mon adresse</button>', $html);
        $html = $this->twig->render('auth/account.twig', $this->context() + [
            'name' => 'Alice', 'email' => 'old@example.com', 'pending_email' => '<new@example.com>', 'email_verified' => false,
        ]);
        self::assertStringContainsString('Votre adresse n’est pas encore vérifiée', $html);
        self::assertStringContainsString('&lt;new@example.com&gt;', $html);
    }

    public function testClientFormShowsSummaryAndFieldErrors(): void
    {
        $html = $this->twig->render('clients/form.twig', $this->context() + [
            'client' => ['name' => '', 'email' => 'rasoa@', 'phone' => '034', 'address' => null],
            'errors' => ['name' => 'Le nom est obligatoire.', 'email' => "L'email n'est pas valide."], 'mode' => 'create',
        ]);
        self::assertStringContainsString('2 champs à corriger avant d’enregistrer.', $html);
        self::assertSame(2, substr_count($html, 'aria-invalid="true"'));
        self::assertSame(2, substr_count($html, 'field has-error'));
        self::assertStringContainsString('Nouveau client', $html);
    }

    public function testClientListPaginates(): void
    {
        $html = $this->twig->render('clients/index.twig', $this->context() + [
            'clients' => [['id' => 1, 'name' => 'A', 'email' => null, 'phone' => null, 'order_count' => 0]],
            'total' => 25, 'page' => 2, 'totalPages' => 3, 'first' => 11, 'last' => 20,
            'q' => 'Rasoa & fils', 'sort' => 'name', 'direction' => 'asc',
        ]);
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        foreach (['next' => '3', 'prev' => '1'] as $relation => $expectedPage) {
            $href = $xpath->evaluate(
                'string(//nav[@aria-label="Pagination des clients"]//a[@rel="' . $relation . '"]/@href)'
            );
            self::assertIsString($href);
            self::assertSame('/clients', parse_url($href, PHP_URL_PATH));
            $query = parse_url($href, PHP_URL_QUERY);
            self::assertIsString($query);
            parse_str($query, $parameters);
            self::assertSame($expectedPage, $parameters['page'] ?? null);
            self::assertSame('Rasoa & fils', $parameters['q'] ?? null);
            self::assertSame('name', $parameters['sort'] ?? null);
            self::assertSame('asc', $parameters['direction'] ?? null);
        }
        self::assertStringContainsString('Clients 11 à 20 sur 25 · page 2 sur 3', $html);
    }

    public function testClientSortLinksKeepSearchAndResetThePage(): void
    {
        $html = $this->twig->render('clients/index.twig', $this->context() + [
            'clients' => [['id' => 1, 'name' => 'Rasoa & fils', 'email' => null, 'phone' => null, 'order_count' => 2]],
            'q' => 'Rasoa & fils', 'sort' => 'order_count', 'direction' => 'asc',
            'total' => 25, 'page' => 2, 'totalPages' => 3, 'first' => 11, 'last' => 20,
        ]);

        self::assertStringContainsString(
            'href="/clients?q=Rasoa%20%26%20fils&amp;sort=order_count&amp;direction=desc&amp;page=1"',
            $html
        );
        foreach (['name', 'email', 'phone'] as $column) {
            self::assertStringContainsString(
                'href="/clients?q=Rasoa%20%26%20fils&amp;sort=' . $column . '&amp;direction=asc&amp;page=1"',
                $html
            );
        }
        self::assertStringContainsString('name="sort" value="order_count"', $html);
        self::assertStringContainsString('name="direction" value="asc"', $html);
        self::assertStringContainsString('aria-sort="ascending"', $html);
    }

    public function testEmptyClientListInvitesToCreateOne(): void
    {
        $html = $this->twig->render('clients/index.twig', $this->context('user') + [
            'clients' => [], 'total' => 0, 'page' => 1, 'totalPages' => 1, 'q' => '', 'sort' => 'name', 'direction' => 'asc',
        ]);
        self::assertStringContainsString('Aucun client pour le moment', $html);
        self::assertStringContainsString('href="/clients/nouveau"', $html);
    }

    public function testClientSearchWithoutResultsOffersToResetSearch(): void
    {
        $html = $this->twig->render('clients/index.twig', $this->context() + [
            'clients' => [], 'total' => 0, 'page' => 1, 'totalPages' => 1, 'q' => 'Introuvable', 'sort' => 'name', 'direction' => 'asc',
        ]);

        self::assertStringContainsString('Aucun client ne correspond à votre recherche', $html);
        self::assertStringContainsString('href="/clients"', $html);
        self::assertStringContainsString('Réinitialiser la recherche', $html);
        self::assertStringNotContainsString('Aucun client pour le moment', $html);
    }

    public function testProductSortAndPaginationLinksKeepTheCurrentCriteria(): void
    {
        $html = $this->twig->render('products/index.twig', $this->context() + [
            'products' => [['id' => 1, 'name' => 'Stylo bleu', 'category_name' => 'Ecriture', 'price' => 300, 'stock' => 5]],
            'categories' => [['id' => 1, 'name' => 'Ecriture']],
            'q' => 'stylo & bleu', 'category_id' => 1, 'sort' => 'price', 'direction' => 'asc',
            'total' => 25, 'page' => 2, 'totalPages' => 3, 'first' => 11, 'last' => 20,
        ]);

        self::assertStringContainsString(
            'href="/produits?q=stylo%20%26%20bleu&amp;category_id=1&amp;sort=price&amp;direction=desc&amp;page=1"',
            $html
        );
        self::assertStringContainsString(
            'href="/produits?q=stylo%20%26%20bleu&amp;category_id=1&amp;sort=name&amp;direction=asc&amp;page=1"',
            $html
        );
        foreach ([1, 3] as $page) {
            self::assertStringContainsString(
                'href="/produits?q=stylo%20%26%20bleu&amp;category_id=1&amp;sort=price&amp;direction=asc&amp;page=' . $page . '"',
                $html
            );
        }
        self::assertStringContainsString('name="sort" value="price"', $html);
        self::assertStringContainsString('name="direction" value="asc"', $html);
        self::assertStringContainsString('aria-sort="ascending"', $html);
    }

    public function testOrderSearchStatusAndDatesAreSelectedAndKeptAcrossPagination(): void
    {
        $html = $this->twig->render('orders/index.twig', $this->context() + [
            'orders' => [[
                'id' => 1, 'ordered_at' => '2026-12-01 09:00:00', 'client_name' => 'Rasoa',
                'author_name' => 'Hery', 'status' => 'validated', 'line_count' => 1, 'total' => 300,
            ]],
            'status_labels' => OrderWorkflow::LABELS, 'status' => 'validated',
            'date_from' => '2026-12-01', 'date_to' => '2026-12-08', 'q' => 'Rasoa & fils',
            'sort' => 'ordered_at', 'direction' => 'desc',
            'total' => 25, 'page' => 2, 'total_pages' => 3, 'first' => 11, 'last' => 20,
        ]);

        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        self::assertSame(
            'Rasoa & fils',
            $xpath->evaluate('string(//input[@name="q" and @data-list-search]/@value)')
        );
        self::assertSame(
            'nonce',
            $xpath->evaluate('string(//script[@src="/js/list-search.js"]/@nonce)')
        );
        self::assertSame(
            'validated',
            $xpath->evaluate('string(//select[@name="status"]/option[@selected]/@value)')
        );
        self::assertSame(
            '2026-12-01',
            $xpath->evaluate('string(//input[@type="date" and @name="date_from"]/@value)')
        );
        self::assertSame(
            '2026-12-08',
            $xpath->evaluate('string(//input[@type="date" and @name="date_to"]/@value)')
        );
        self::assertSame(0.0, $xpath->evaluate('count(//form[@method="get"]//input[@name="page"])'));
        foreach (['next' => '3', 'prev' => '1'] as $relation => $expectedPage) {
            $href = $xpath->evaluate(
                'string(//nav[@aria-label="Pagination des commandes"]//a[@rel="' . $relation . '"]/@href)'
            );
            self::assertIsString($href);
            self::assertSame('/commandes', parse_url($href, PHP_URL_PATH));
            $query = parse_url($href, PHP_URL_QUERY);
            self::assertIsString($query);
            parse_str($query, $parameters);
            self::assertSame($expectedPage, $parameters['page'] ?? null);
            self::assertSame('validated', $parameters['status'] ?? null);
            self::assertSame('2026-12-01', $parameters['date_from'] ?? null);
            self::assertSame('2026-12-08', $parameters['date_to'] ?? null);
            self::assertSame('Rasoa & fils', $parameters['q'] ?? null);
            self::assertSame('ordered_at', $parameters['sort'] ?? null);
            self::assertSame('desc', $parameters['direction'] ?? null);
        }
        self::assertSame('ordered_at', $xpath->evaluate('string(//input[@name="sort"]/@value)'));
        self::assertSame('desc', $xpath->evaluate('string(//input[@name="direction"]/@value)'));
        self::assertSame(1.0, $xpath->evaluate('count(//th[@aria-sort="descending"])'));
        $links = $xpath->query('//thead//th/a');
        self::assertNotFalse($links);
        self::assertCount(7, $links);
        $columns = [];
        foreach ($links as $link) {
            self::assertInstanceOf(\DOMElement::class, $link);
            $href = $link->getAttribute('href');
            self::assertSame('/commandes', parse_url($href, PHP_URL_PATH));
            $query = parse_url($href, PHP_URL_QUERY);
            self::assertIsString($query);
            parse_str($query, $parameters);
            self::assertSame('1', $parameters['page'] ?? null);
            self::assertSame('asc', $parameters['direction'] ?? null);
            self::assertSame('validated', $parameters['status'] ?? null);
            self::assertSame('2026-12-01', $parameters['date_from'] ?? null);
            self::assertSame('2026-12-08', $parameters['date_to'] ?? null);
            self::assertSame('Rasoa & fils', $parameters['q'] ?? null);
            $columns[] = $parameters['sort'] ?? null;
        }
        self::assertSame(array_keys(\App\Model\Order::SORT_COLUMNS), $columns);
    }

    public function testEmptyOrderListDistinguishesActiveFiltersFromAnEmptyDatabase(): void
    {
        $cases = [
            ['status' => null, 'date_from' => null, 'date_to' => null, 'q' => ''],
            ['status' => 'delivered', 'date_from' => null, 'date_to' => null, 'q' => ''],
            ['status' => null, 'date_from' => '2026-12-01', 'date_to' => null, 'q' => ''],
            ['status' => null, 'date_from' => null, 'date_to' => '2026-12-08', 'q' => ''],
            ['status' => null, 'date_from' => null, 'date_to' => null, 'q' => 'Introuvable'],
        ];
        foreach ($cases as $index => $filters) {
            $html = $this->twig->render('orders/index.twig', $this->context() + [
                'orders' => [], 'total' => 0, 'status_labels' => OrderWorkflow::LABELS,
                'sort' => 'ordered_at', 'direction' => 'desc',
            ] + $filters);

            if ($index === 0) {
                self::assertStringContainsString('Aucune commande pour le moment', $html);
            } else {
                self::assertStringContainsString('Aucune commande ne correspond aux filtres', $html);
                self::assertStringContainsString('Réinitialiser les filtres', $html);
                self::assertStringContainsString('href="/commandes"', $html);
                self::assertStringNotContainsString('Aucune commande pour le moment', $html);
            }
        }
    }

    public function testResetPasswordFormUsesTheLinkTokenAndNeverRepopulatesPasswords(): void
    {
        $html = $this->twig->render('auth/reset_password.twig', array_replace($this->context('guest'), [
            'base_url' => '/shop/', 'token' => 'a/b?"', 'csrf_token' => 'csrf-token',
            'password' => 'must-not-appear', 'password_confirmation' => 'must-not-appear',
            'field_errors' => ['password' => 'Trop court <script>bad()</script>', 'password_confirmation' => 'Confirmation différente.'],
        ]));
        self::assertStringContainsString('action="/shop/mot-de-passe-reinitialiser/a%2Fb%3F%22"', $html);
        self::assertStringContainsString('name="csrf_token" value="csrf-token"', $html);
        self::assertStringContainsString('href="/shop/connexion"', $html);
        self::assertStringContainsString('aria-describedby="password-help password-error"', $html);
        self::assertStringContainsString('aria-describedby="password-confirmation-error"', $html);
        self::assertStringNotContainsString('must-not-appear', $html);
        self::assertStringNotContainsString('<script>bad()</script>', $html);
        self::assertSame(2, substr_count($html, 'aria-invalid="true"'));
        self::assertSame(2, substr_count($html, 'autocomplete="new-password" minlength="12" maxlength="72"'));
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        self::assertSame(2.0, $xpath->evaluate('count(//input[@type="password"])'));
        self::assertSame(0.0, $xpath->evaluate('count(//input[@type="password"]/@value)'));
    }

    public function testInvalidResetLinkViewOffersAnotherRequestWithoutAPasswordForm(): void
    {
        $html = $this->twig->render('auth/reset_password.twig', $this->context('guest') + ['invalid_token' => true]);
        self::assertStringContainsString('Ce lien est invalide ou a expiré.', $html);
        self::assertStringContainsString('href="/mot-de-passe-oublie"', $html);
        self::assertStringNotContainsString('type="password"', $html);
    }

    public function testForgotPasswordFormRendersWithOnlyTheCsrfToken(): void
    {
        $html = $this->twig->render('auth/forgot_password.twig', array_replace($this->context('guest'), ['base_url' => '/shop/', 'csrf_token' => 'forgot-token']));
        self::assertStringContainsString('action="/shop/mot-de-passe-oublie"', $html);
        self::assertStringContainsString('name="csrf_token" value="forgot-token"', $html);
        self::assertStringContainsString('name="email" type="email"', $html);
        self::assertStringContainsString('value="" maxlength="254" required', $html);
        self::assertStringContainsString('href="/shop/connexion"', $html);
        self::assertStringContainsString('class="auth-shell"', $html);
        self::assertStringNotContainsString('type="password"', $html);
        self::assertStringContainsString('src="/shop/js/forms.js" nonce="nonce" defer', $html);
    }

    public function testForgotPasswordFormKeepsEmailAndEscapesItsMessages(): void
    {
        $email = '" autofocus onfocus="alert(1)';
        $html = $this->twig->render('auth/forgot_password.twig', $this->context('guest') + [
            'csrf_token' => 'token', 'email' => $email,
            'field_errors' => ['email' => 'Adresse invalide <script>bad()</script>'],
            'notice' => 'Si un compte correspond à cette adresse, un lien vous sera envoyé.',
        ]);
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        self::assertSame($email, $xpath->evaluate('string(//input[@name="email"]/@value)'));
        self::assertSame('true', $xpath->evaluate('string(//input[@name="email"]/@aria-invalid)'));
        self::assertSame('email-error', $xpath->evaluate('string(//input[@name="email"]/@aria-describedby)'));
        self::assertSame(0.0, $xpath->evaluate('count(//input[@onfocus])'));
        self::assertStringNotContainsString('<script>bad()</script>', $html);
        self::assertSame(1.0, $xpath->evaluate('count(//div[@role="status"])'));
    }

    public function testGuestPagesUseTheCentredCard(): void
    {
        $html = $this->twig->render('auth/register.twig', $this->context('guest') + ['errors' => [], 'name' => '', 'email' => '', 'csrf_token' => 't']);
        self::assertStringContainsString('class="auth-shell"', $html);
        self::assertStringNotContainsString('app-sidebar', $html);
        $html = $this->twig->render('errors/not_found.twig', $this->context('guest'));
        self::assertStringContainsString('Page introuvable', $html);
    }

    public function testRegistrationErrorsDescribeTheirOwnFieldsAndKeepNonSecretInput(): void
    {
        $errors = [
            'name' => 'Invalid name <script>bad()</script>', 'email' => 'Invalid email',
            'password' => 'Invalid password', 'password_confirmation' => 'Confirmation does not match',
        ];
        $data = [
            'name' => 'Alice <b>', 'email' => 'invalid', 'csrf_token' => 't',
            'errors' => array_values($errors), 'field_errors' => $errors,
        ];
        $html = $this->twig->render('auth/register.twig', $this->context('guest') + $data);
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        foreach (['name' => 'name-error', 'email' => 'email-error', 'password' => 'password-error', 'password_confirmation' => 'password-confirmation-error'] as $id => $errorId) {
            self::assertSame('true', $xpath->evaluate('string(//input[@id="' . $id . '"]/@aria-invalid)'));
            $describedBy = $xpath->evaluate('string(//input[@id="' . $id . '"]/@aria-describedby)');
            self::assertIsString($describedBy);
            self::assertContains($errorId, explode(' ', $describedBy));
            self::assertSame(1.0, $xpath->evaluate('count(//input[@id="' . $id . '"]/../p[@id="' . $errorId . '"])'));
        }
        self::assertSame('password-help password-error', $xpath->evaluate('string(//input[@id="password"]/@aria-describedby)'));
        self::assertSame('Alice <b>', $xpath->evaluate('string(//input[@id="name"]/@value)'));
        self::assertSame('invalid', $xpath->evaluate('string(//input[@id="email"]/@value)'));
        self::assertSame(0.0, $xpath->evaluate('count(//input[@type="password"]/@value)'));
        self::assertSame(1.0, $xpath->evaluate('count(//div[@role="alert"])'));
        self::assertStringNotContainsString('<script>bad()</script>', $html);

        $html = $this->twig->render('auth/register.twig', $this->context('guest') + array_replace($data, [
            'errors' => ['Expired form'], 'field_errors' => ['form' => 'Expired form'],
        ]));
        self::assertStringContainsString('Expired form', $html);
        self::assertStringNotContainsString('aria-invalid="true"', $html);
    }

    public function testOrderErrorsDescribeTheCorrectLineFieldsInCreateAndEditForms(): void
    {
        foreach ([false, true] as $editing) {
            $errors = [
                'lines.0.quantity' => 'Invalid quantity',
                'lines.1.product_id' => 'Duplicate product <script>bad()</script>',
                'lines' => 'Invalid number of lines',
            ];
            if (!$editing) {
                $errors['client_id'] = 'Invalid client';
            }
            $html = $this->twig->render('orders/create.twig', $this->context() + [
                'request_owner' => 1, 'request_key' => str_repeat('a', 64), 'editing' => $editing, 'order_id' => 1, 'client_name' => 'Rasoa', 'client_id' => '1',
                'clients' => [['id' => 1, 'name' => 'Rasoa']],
                'products' => [['id' => 1, 'name' => 'Stylo', 'price' => 300]], 'price_snapshots' => [],
                'lines' => [['product_id' => '1', 'quantity' => '0'], ['product_id' => '1', 'quantity' => '2']],
                'errors' => array_values($errors), 'field_errors' => $errors,
            ]);
            $document = new \DOMDocument();
            $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new \DOMXPath($document);
            foreach (['quantity-0', 'product-1'] as $id) {
                self::assertSame('true', $xpath->evaluate('string(//*[@id="' . $id . '"]/@aria-invalid)'));
                self::assertSame($id . '-error', $xpath->evaluate('string(//*[@id="' . $id . '"]/@aria-describedby)'));
                self::assertSame(1.0, $xpath->evaluate('count(//*[@id="' . $id . '"]/../p[@id="' . $id . '-error"])'));
            }
            self::assertSame(0.0, $xpath->evaluate('count(//*[@id="quantity-1" or @id="product-0"]/@aria-invalid)'));
            self::assertSame('0', $xpath->evaluate('string(//input[@id="quantity-0"]/@value)'));
            self::assertSame('2', $xpath->evaluate('string(//input[@id="quantity-1"]/@value)'));
            self::assertSame(2.0, $xpath->evaluate('count(//select[contains(@class,"product-select")]/option[@selected and @value="1"])'));
            self::assertSame(1.0, $xpath->evaluate('count(//*[@id="lines-error"])'));
            self::assertSame(1.0, $xpath->evaluate('count(//div[@role="alert"])'));
            self::assertStringNotContainsString('<script>bad()</script>', $html);
            if (!$editing) {
                self::assertSame('true', $xpath->evaluate('string(//select[@id="client_id"]/@aria-invalid)'));
                self::assertSame('client-error', $xpath->evaluate('string(//select[@id="client_id"]/@aria-describedby)'));
                self::assertSame(1.0, $xpath->evaluate('count(//select[@id="client_id"]/../p[@id="client-error"])'));
            }
        }
    }

    public function testLoginErrorsAreAttachedToTheirFieldsWithoutRepopulatingThePassword(): void
    {
        $html = $this->twig->render('auth/login.twig', $this->context('guest') + [
            'email' => 'invalid', 'csrf_token' => 't', 'error' => 'Invalid credentials',
            'field_errors' => ['email' => 'Invalid email', 'password' => 'Invalid password'],
        ]);
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        foreach (['email', 'password'] as $id) {
            self::assertSame('true', $xpath->evaluate('string(//input[@id="' . $id . '"]/@aria-invalid)'));
            self::assertSame($id . '-error', $xpath->evaluate('string(//input[@id="' . $id . '"]/@aria-describedby)'));
            self::assertSame(1.0, $xpath->evaluate('count(//input[@id="' . $id . '"]/../p[@id="' . $id . '-error"])'));
        }
        self::assertSame('invalid', $xpath->evaluate('string(//input[@id="email"]/@value)'));
        self::assertSame('72', $xpath->evaluate('string(//input[@id="password"]/@maxlength)'));
        self::assertSame(0.0, $xpath->evaluate('count(//input[@type="password"]/@value)'));
        self::assertSame(1.0, $xpath->evaluate('count(//script[@src="/js/forms.js" and @nonce="nonce" and @defer])'));
    }

    public function testOrderScriptCarriesTheCspNonce(): void
    {
        $source = file_get_contents(__DIR__ . '/../../app/views/orders/create.twig');
        self::assertIsString($source);
        self::assertStringContainsString('js/orders.js" nonce="{{ csp_nonce }}"', $source);
    }
}
