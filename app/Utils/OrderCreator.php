<?php

declare(strict_types=1);

namespace App\Utils;

use App\Model\Client;
use App\Model\Order;
use App\Model\OrderLine;
use App\Model\OrderStatusHistory;
use App\Model\Product;
use App\Model\User;
use flight\database\SimplePdo;
use DomainException;
use PDOException;
use Throwable;

class OrderCreator
{
    /** @var SimplePdo */
    private $db;
    /** @var Permissions */
    private $permissions;
    /** @var AuditLogger */
    private $audit;

    public function __construct(SimplePdo $db, Permissions $permissions, AuditLogger $audit)
    {
        $this->db = $db;
        $this->permissions = $permissions;
        $this->audit = $audit;
    }

    /** @param list<array{product_id:string,quantity:string}> $rows */
    public function create(int $userId, string $clientId, array $rows, ?string $requestKey = null): int
    {
        return $this->write($userId, $clientId, $rows, null, $requestKey);
    }

    /** @param list<array{product_id:string,quantity:string}> $rows */
    public function update(int $userId, int $orderId, array $rows): void
    {
        $this->write($userId, '', $rows, $orderId);
    }

    public function editable(int $userId, int $orderId): Order
    {
        $order = new Order($this->db);
        $order->find($orderId);
        if (!$order->isHydrated() || $order->deleted_at !== null) {
            throw new DomainException('Commande introuvable.', 404);
        }
        $user = (new User($this->db))->activeById($userId);
        if ($user === null || !$this->permissions->canUpdateOrder($user->role, $userId, (int) $order->user_id)) {
            throw new DomainException('Accès interdit.', 403);
        }
        if ($order->status !== 'draft') {
            throw new DomainException('Seules les commandes en brouillon peuvent être modifiées.', 409);
        }
        return $order;
    }

    /** @param list<array{product_id:string,quantity:string}> $rows */
    private function write(int $userId, string $clientId, array $rows, ?int $orderId, ?string $requestKey = null): int
    {
        $this->db->beginTransaction();
        try {
            if ($requestKey !== null) {
                if (preg_match('/^[a-f0-9]{64}$/D', $requestKey) !== 1) {
                    throw new DomainException('La clé de la demande est invalide. Rechargez le formulaire.', 422);
                }
                // First operation is a write: serialize this user's creation requests.
                $this->db->runQuery('UPDATE users SET id = id WHERE id = ?', [$userId]);
            }
            if ($orderId !== null) {
                // Serialize line changes with status transitions on this order.
                $this->db->runQuery('UPDATE orders SET id = id WHERE id = ? AND deleted_at IS NULL', [$orderId]);
            }
            $user = (new User($this->db))->activeById($userId);
            if ($user === null || !$this->permissions->allows($user->role, 'orders.create')) {
                throw new DomainException('Utilisateur non autorisé.', 403);
            }
            if ($requestKey !== null) {
                $payload = hash('sha256', json_encode(['client_id' => $clientId, 'lines' => $rows], JSON_THROW_ON_ERROR));
                $previous = $this->reserveRequest($userId, $requestKey, $payload);
                if ($previous !== null) {
                    $this->db->commit();
                    return $previous;
                }
            }
            $order = $orderId !== null ? $this->editable($userId, $orderId) : new Order($this->db);
            /** @var array<int, OrderLine> $existing */
            $existing = [];
            if ($orderId !== null) {
                /** @var list<OrderLine> $storedLines */
                $storedLines = (new OrderLine($this->db))->eq('order_id', $orderId)->findAll();
                foreach ($storedLines as $stored) {
                    $existing[(int) $stored->product_id] = $stored;
                }
            }
            $errors = [];
            if ($orderId === null) {
                $client = new Client($this->db);
                $id = filter_var($clientId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false || !$client->find($id)->isHydrated() || $client->deleted_at !== null) {
                    $errors['client_id'] = 'Sélectionnez un client existant et actif.';
                } else {
                    $order->client_id = (int) $client->id;
                }
            }
            if (count($rows) < 1 || count($rows) > 100) {
                $errors['lines'] = 'La commande doit contenir entre 1 et 100 lignes.';
            }
            $lines = [];
            $seen = [];
            $total = 0;
            foreach (array_slice($rows, 0, 100) as $index => $row) {
                $number = $index + 1;
                $productId = filter_var($row['product_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $quantity = filter_var($row['quantity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
                $product = new Product($this->db);
                if ($productId === false || !$product->find($productId)->isHydrated() || ($product->deleted_at !== null && !isset($existing[$productId]))) {
                    $errors["lines.{$index}.product_id"] = "Ligne {$number} : sélectionnez un produit actif.";
                    continue;
                }
                if ($quantity === false) {
                    $errors["lines.{$index}.quantity"] = "Ligne {$number} : la quantité doit être un entier entre 1 et 1 000 000.";
                    continue;
                }
                if (isset($seen[$productId])) {
                    $errors["lines.{$index}.product_id"] = "Ligne {$number} : ce produit figure déjà dans la commande. Regroupez les quantités.";
                    continue;
                }
                $seen[$productId] = true;
                // Calculate in hundredths; never accept a price or total from the browser.
                $price = isset($existing[$productId]) ? (string) $existing[$productId]->unit_price : (string) $product->price;
                if (!preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D', $price, $matches)) {
                    $errors["lines.{$index}.product_id"] = "Ligne {$number} : le prix enregistré pour ce produit est invalide.";
                    continue;
                }
                $unit = (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
                $amount = $unit * $quantity;
                if ($amount > 999999999999 || $total + $amount > 999999999999) {
                    $errors["lines.{$index}.quantity"] = 'Le montant maximal de la commande est dépassé.';
                    continue;
                }
                $total += $amount;
                $lines[] = ['product_id' => $productId, 'quantity' => $quantity, 'unit' => $unit, 'amount' => $amount];
            }
            if ($errors !== []) {
                throw new OrderValidationException(array_values($errors), $errors);
            }
            $order->total = self::decimal($total);
            $order->updated_at = date('Y-m-d H:i:s');
            if ($orderId === null) {
                $order->user_id = $userId;
                $order->status = 'draft';
                $order->ordered_at = date('Y-m-d H:i:s');
                $order->insert();
            } else {
                $order->save();
            }
            foreach ($lines as $data) {
                $line = $existing[$data['product_id']] ?? new OrderLine($this->db);
                $line->order_id = (int) $order->id;
                $line->product_id = $data['product_id'];
                $line->quantity = $data['quantity'];
                $line->unit_price = self::decimal($data['unit']);
                $line->line_total = self::decimal($data['amount']);
                $line->updated_at = date('Y-m-d H:i:s');
                $line->save();
                unset($existing[$data['product_id']]);
            }
            foreach ($existing as $removed) {
                $this->audit->deleted($userId, 'order_lines', (int) $removed->id, true);
                $removed->delete();
            }
            if ($orderId === null) {
                (new OrderStatusHistory($this->db))->copyFrom([
                    'order_id' => (int) $order->id, 'old_status' => null, 'new_status' => 'draft',
                    'user_id' => $userId, 'created_at' => date('Y-m-d H:i:s'),
                ])->insert();
            }
            if ($requestKey !== null) {
                $this->db->runQuery(
                    'UPDATE order_creation_requests SET order_id = ? WHERE user_id = ? AND request_key = ?',
                    [(int) $order->id, $userId, $requestKey]
                );
            }
            $this->db->commit();
            return (int) $order->id;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function reserveRequest(int $userId, string $key, string $payloadHash): ?int
    {
        try {
            $this->db->runQuery(
                'INSERT INTO order_creation_requests (user_id, request_key, payload_hash, created_at) VALUES (?, ?, ?, ?)',
                [$userId, $key, $payloadHash, date('Y-m-d H:i:s')]
            );
            return null;
        } catch (PDOException $exception) {
            if (!in_array((string) $exception->getCode(), ['23000', '23505'], true)) { throw $exception; }
            $previous = $this->db->fetchRow(
                'SELECT payload_hash, order_id FROM order_creation_requests WHERE user_id = ? AND request_key = ?', [$userId, $key]
            );
            if ($previous === null) { throw $exception; }
            if (!hash_equals((string) $previous['payload_hash'], $payloadHash)) {
                throw new DomainException('Cette demande a déjà été enregistrée avec des données différentes. Consultez la liste des commandes.', 409);
            }
            $id = $previous['order_id'];
            $order = $id !== null ? (new Order($this->db))->isNull('deleted_at')->eq('user_id', $userId)->find((int) $id) : null;
            if ($order === null || !$order->isHydrated()) {
                throw new DomainException('La commande de cette demande a été archivée ou supprimée. Consultez la corbeille.', 409);
            }
            return (int) $id;
        }
    }

    private static function decimal(int $amount): string
    {
        return intdiv($amount, 100) . '.' . str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
