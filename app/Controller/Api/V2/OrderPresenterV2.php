<?php

declare(strict_types=1);

namespace App\Controller\Api\V2;

use App\Model\Order;
use App\Model\OrderLine;

final class OrderPresenterV2
{
    /**
     * @param list<Order> $orders
     * @return list<array<string, mixed>>
     */
    public static function many(array $orders): array
    {
        return array_map(static function (Order $order): array {
            return [
                'id' => (int) $order->id,
                'client' => isset($order->client_name) ? (string) $order->client_name : null,
                'auteur' => isset($order->author_name) ? (string) $order->author_name : null,
                'date_commande' => (string) $order->ordered_at,
                'statut' => (string) $order->status,
                'lignes' => isset($order->line_count) ? (int) $order->line_count : 0,
                'montant' => self::money((int) round((float) $order->total)),
            ];
        }, $orders);
    }

    /**
     * @param list<OrderLine> $lines
     * @return array<string, mixed>
     */
    public static function one(Order $order, array $lines, ?string $client, ?string $author): array
    {
        return [
            'id' => (int) $order->id,
            'client' => $client,
            'auteur' => $author,
            'date_commande' => (string) $order->ordered_at,
            'statut' => (string) $order->status,
            'lignes' => array_map(static function (OrderLine $line): array {
                return [
                    'produit' => isset($line->product_name) ? (string) $line->product_name : null,
                    'quantite' => (int) $line->quantity,
                    'prix_unitaire' => self::money((int) round((float) $line->unit_price)),
                    'montant' => self::money((int) round((float) $line->line_total)),
                ];
            }, $lines),
            'montant' => self::money((int) round((float) $order->total)),
        ];
    }

    /** @return array{valeur: int, devise: string} */
    private static function money(int $amount): array
    {
        return ['valeur' => $amount, 'devise' => 'MGA'];
    }
}
