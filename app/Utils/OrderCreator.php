<?php

declare(strict_types=1);

namespace App\Utils;

use App\Model\Client;
use App\Model\Order;
use App\Model\OrderLine;
use App\Model\Product;
use App\Model\User;
use flight\database\SimplePdo;
use DomainException;
use Throwable;

class OrderCreator
{
    /** @var SimplePdo */
    private $db;
    /** @var Permissions */
    private $permissions;

    public function __construct(SimplePdo $db, Permissions $permissions)
    {
        $this->db = $db;
        $this->permissions = $permissions;
    }

    /** @param list<array{product_id:string,quantity:string}> $rows */
    public function create(int $userId, string $clientId, array $rows): int
    {
        $this->db->beginTransaction();
        try {
            $user = (new User($this->db))->activeById($userId);
            if ($user === null || !$this->permissions->allows($user->role, 'orders.create')) {
                throw new DomainException('Utilisateur non autorisé.');
            }
            $errors = [];
            $client = new Client($this->db);
            $id = filter_var($clientId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || !$client->find($id)->isHydrated() || $client->deleted_at !== null) {
                $errors[] = 'Sélectionnez un client existant et actif.';
            }
            if (count($rows) < 1 || count($rows) > 100) {
                $errors[] = 'La commande doit contenir entre 1 et 100 lignes.';
            }
            $lines = [];
            $seen = [];
            $total = 0;
            foreach (array_slice($rows, 0, 100) as $index => $row) {
                $number = $index + 1;
                $productId = filter_var($row['product_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $quantity = filter_var($row['quantity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
                $product = new Product($this->db);
                if ($productId === false || !$product->find($productId)->isHydrated() || $product->deleted_at !== null) {
                    $errors[] = "Ligne {$number} : sélectionnez un produit actif.";
                    continue;
                }
                if ($quantity === false) {
                    $errors[] = "Ligne {$number} : la quantité doit être un entier entre 1 et 1 000 000.";
                    continue;
                }
                if (isset($seen[$productId])) {
                    $errors[] = "Ligne {$number} : ce produit figure déjà dans la commande. Regroupez les quantités.";
                    continue;
                }
                $seen[$productId] = true;
                // Calculate in hundredths; never accept a price or total from the browser.
                $price = (string) $product->price;
                if (!preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D', $price, $matches)) {
                    $errors[] = "Ligne {$number} : le prix enregistré pour ce produit est invalide.";
                    continue;
                }
                $unit = (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
                $amount = $unit * $quantity;
                if ($amount > 999999999999 || $total + $amount > 999999999999) {
                    $errors[] = 'Le montant maximal de la commande est dépassé.';
                    continue;
                }
                $total += $amount;
                $lines[] = ['product_id' => $productId, 'quantity' => $quantity, 'unit' => $unit, 'amount' => $amount];
            }
            if ($errors !== []) {
                throw new OrderValidationException($errors);
            }
            $order = new Order($this->db);
            $order->client_id = (int) $client->id;
            $order->user_id = $userId;
            $order->status = 'draft';
            $order->ordered_at = date('Y-m-d H:i:s');
            $order->total = self::decimal($total);
            $order->insert();
            foreach ($lines as $data) {
                $line = new OrderLine($this->db);
                $line->order_id = (int) $order->id;
                $line->product_id = $data['product_id'];
                $line->quantity = $data['quantity'];
                $line->unit_price = self::decimal($data['unit']);
                $line->line_total = self::decimal($data['amount']);
                $line->insert();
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

    private static function decimal(int $amount): string
    {
        return intdiv($amount, 100) . '.' . str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }
}
