<?php

declare(strict_types=1);

namespace App\Utils;

use App\Model\Client;
use App\Model\Order;
use App\Model\OrderLine;
use App\Model\OrderStatusHistory;
use App\Model\User;
use DomainException;
use flight\database\SimplePdo;
use Throwable;

final class OrderWorkflow
{
    public const LABELS = [
        'draft' => 'Brouillon', 'validated' => 'Validée',
        'delivered' => 'Livrée', 'cancelled' => 'Annulée',
    ];
    private const TRANSITIONS = [
        'draft' => ['validated', 'cancelled'],
        'validated' => ['delivered', 'cancelled'],
        'delivered' => [],
        'cancelled' => [],
    ];

    /** @var SimplePdo */
    private $db;
    /** @var Permissions */
    private $permissions;

    public function __construct(SimplePdo $db, Permissions $permissions)
    {
        $this->db = $db;
        $this->permissions = $permissions;
    }

    /** @return list<string> */
    public function available(string $role, int $userId, int $ownerId, string $status): array
    {
        $allowed = [];
        foreach (self::TRANSITIONS[$status] ?? [] as $target) {
            if ($this->authorized($role, $userId, $ownerId, $target)) {
                $allowed[] = $target;
            }
        }
        return $allowed;
    }

    private function authorized(string $role, int $userId, int $ownerId, string $target): bool
    {
        return $userId > 0 && ($target === 'cancelled'
            ? $this->permissions->allows($role, 'orders.cancel')
            : $this->permissions->canUpdateOrder($role, $userId, $ownerId));
    }

    public function transition(int $userId, int $orderId, string $target): void
    {
        $this->db->beginTransaction();
        try {
            // Acquire the same order lock as line editing, before reading its state.
            $this->db->runQuery('UPDATE orders SET id = id WHERE id = ? AND deleted_at IS NULL', [$orderId]);
            $order = new Order($this->db);
            $order->find($orderId);
            if (!$order->isHydrated() || $order->deleted_at !== null) {
                throw new DomainException('Commande introuvable.', 404);
            }
            $user = (new User($this->db))->activeById($userId);
            if ($user === null || !$this->authorized($user->role, $userId, (int) $order->user_id, $target)) {
                throw new DomainException('Accès interdit.', 403);
            }
            if (!isset(self::LABELS[$target])) {
                throw new DomainException('Le statut demandé est invalide.', 422);
            }
            if (!in_array($target, self::TRANSITIONS[$order->status] ?? [], true)) {
                throw new DomainException('Ce changement de statut n’est pas autorisé depuis l’état actuel.', 409);
            }
            if ($target === 'validated') {
                $client = new Client($this->db);
                $client->find($order->client_id);
                if (!$client->isHydrated() || $client->deleted_at !== null) {
                    throw new DomainException('Le client doit être actif pour valider la commande.', 409);
                }
            }
            $from = $order->status;
            $timestamp = date('Y-m-d H:i:s');
            $changed = $this->db->runQuery(
                'UPDATE orders SET status = ?, updated_at = ? WHERE id = ? AND status = ? AND deleted_at IS NULL',
                [$target, $timestamp, $orderId, $from]
            );
            if ($changed->rowCount() !== 1) {
                throw new DomainException('La commande a changé. Rechargez la page.', 409);
            }
            if ($target === 'validated' || ($target === 'cancelled' && $from === 'validated')) {
                $quantities = $this->quantities($orderId);
                // Lock products in a stable order, including across different orders.
                ksort($quantities);
                foreach ($quantities as $productId => $quantity) {
                    if ($target === 'validated') {
                        $statement = $this->db->runQuery(
                            'UPDATE products SET stock = stock - ?, updated_at = ? '
                            . 'WHERE id = ? AND deleted_at IS NULL AND stock >= ?',
                            [$quantity, $timestamp, $productId, $quantity]
                        );
                        $error = 'Stock insuffisant ou produit indisponible (n° ' . $productId . ').';
                    } else {
                        // Archived products still receive their stock back on cancellation.
                        $statement = $this->db->runQuery(
                            'UPDATE products SET stock = stock + ?, updated_at = ? WHERE id = ? AND stock <= ?',
                            [$quantity, $timestamp, $productId, 2147483647 - $quantity]
                        );
                        $error = 'Impossible de restituer le stock du produit n° ' . $productId . '.';
                    }
                    if ($statement->rowCount() !== 1) {
                        throw new DomainException($error, 409);
                    }
                }
            }
            (new OrderStatusHistory($this->db))->copyFrom([
                'order_id' => $orderId, 'old_status' => $from, 'new_status' => $target,
                'user_id' => $userId, 'created_at' => $timestamp,
            ])->insert();
            $this->db->commit();
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) { $this->db->rollBack(); }
            throw $exception;
        }
    }

    /** @return array<int, int> */
    private function quantities(int $orderId): array
    {
        /** @var list<OrderLine> $lines */
        $lines = (new OrderLine($this->db))->eq('order_id', $orderId)->findAll();
        if ($lines === []) {
            throw new DomainException('La commande doit contenir au moins une ligne.', 409);
        }
        $quantities = [];
        foreach ($lines as $line) {
            $quantity = filter_var($line->quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
            $productId = (int) $line->product_id;
            if ($quantity === false || $productId < 1) {
                throw new DomainException('Une ligne de la commande contient une quantité invalide.', 409);
            }
            $quantities[$productId] = ($quantities[$productId] ?? 0) + $quantity;
            if ($quantities[$productId] > 2147483647) {
                throw new DomainException('La quantité cumulée est trop élevée.', 409);
            }
        }
        return $quantities;
    }
}
