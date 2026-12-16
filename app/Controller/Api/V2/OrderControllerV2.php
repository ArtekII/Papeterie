<?php

declare(strict_types=1);

namespace App\Controller\Api\V2;

use App\Controller\Api\V1\OrderControllerV1;
use App\Model\Order;
use App\Model\OrderLine;
use App\Utils\ArchiveManager;
use App\Utils\Config;
use App\Utils\OrderCreator;
use App\Utils\OrderValidationException;
use App\Utils\OrderWorkflow;
use DomainException;
use flight\database\SimplePdo;
use flight\Engine;

class OrderControllerV2 extends OrderControllerV1
{
    /** @var ApiResponderV2 */
    private $v2Responder;

    public function __construct(
        SimplePdo $db,
        ApiResponderV2 $responder,
        Engine $app,
        Config $config,
        OrderCreator $creator,
        ArchiveManager $archives
    ) {
        parent::__construct($db, $responder, $app, $config, $creator, $archives);
        $this->v2Responder = $responder;
    }

    public function index(): void
    {
        $query = $this->app->request()->query;
        $page = $this->positiveInteger($query['page'] ?? '1', intdiv(PHP_INT_MAX, 100));
        $limit = $this->positiveInteger($query['limite'] ?? '10', 100);
        $status = $query['statut'] ?? null;
        $errors = [];
        if ($page === null) { $errors['page'] = 'entier positif attendu'; }
        if ($limit === null) { $errors['limite'] = 'entier entre 1 et 100 attendu'; }
        if ($status !== null && (!is_string($status) || !isset(OrderWorkflow::LABELS[$status]))) {
            $errors['statut'] = 'statut autorisé attendu';
        }
        if ($errors !== []) {
            $this->v2Responder->validation('Paramètres de liste invalides.', $errors);
            return;
        }
        // Guards also make the pagination and status types explicit to PHPStan.
        if ($page === null || $limit === null || ($status !== null && !is_string($status))) { return; }
        $orders = (new Order($this->db))->activePage($limit, ($page - 1) * $limit, $status);
        $total = (new Order($this->db))->countActive($status);
        $this->v2Responder->page(OrderPresenterV2::many($orders), [
            'page' => $page, 'limite' => $limit, 'total' => $total,
        ]);
    }

    protected function version(): string
    {
        return 'v2';
    }

    /**
     * @param list<OrderLine> $lines
     * @return array<string, mixed>
     */
    protected function presentOrder(Order $order, array $lines, ?string $client, ?string $author): array
    {
        return OrderPresenterV2::one($order, $lines, $client, $author);
    }

    protected function writeError(DomainException $exception): void
    {
        if ($exception instanceof OrderValidationException) {
            $this->v2Responder->validation($exception->getMessage(), $exception->fieldErrors());
            return;
        }
        parent::writeError($exception);
    }

    /** @param mixed $value */
    private function positiveInteger($value, int $maximum): ?int
    {
        if (!is_string($value) && !is_int($value)) { return null; }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $maximum]]);
        return $number === false ? null : $number;
    }
}
