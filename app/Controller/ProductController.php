<?php

declare(strict_types=1);

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;
use flight\util\Collection;

class ProductController
{
    private const PER_PAGE = 10;

    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    /**
     * @param Engine $app
     */
    public function __construct(Engine $app, SimplePdo $db)
    {
        $this->app = $app;
        $this->db = $db;
    }

    public function index(): void
    {
        $page = (int) $this->app->request()->query['page'];
        if ($page < 1) {
            $page = 1;
        }

        $totalRow = $this->db->fetchRow(
            'SELECT COUNT(*) AS total FROM products WHERE deleted_at IS NULL'
        );
        $total = $totalRow instanceof Collection ? (int) ($totalRow['total'] ?? 0) : 0;
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        if ($page > $totalPages) {
            $page = $totalPages;
        }

        $offset = ($page - 1) * self::PER_PAGE;
        $products = $this->db->fetchAll(
            'SELECT p.*, c.name AS category_name
             FROM products p
             JOIN categories c ON c.id = p.category_id
             WHERE p.deleted_at IS NULL
             ORDER BY p.id DESC
             LIMIT ? OFFSET ?',
            [self::PER_PAGE, $offset]
        );

        $this->app->render('products/index', [
            'products' => $products,
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
        ]);
    }

    /**
     * @param string|int $id
     */
    public function show($id): void
    {
        $product = $this->findActiveProduct((int) $id);
        if ($product === null) {
            $this->app->halt(404, 'Produit introuvable');
            return;
        }

        $this->app->render('products/show', [
            'product' => $product,
        ]);
    }

    public function create(): void
    {
        $this->app->render('products/form', [
            'product' => $this->emptyProduct(),
            'categories' => $this->activeCategories(),
            'errors' => [],
            'mode' => 'create',
        ]);
    }

    public function store(): void
    {
        $product = $this->readProductInput();
        $errors = $this->validateProduct($product);

        if ($errors !== []) {
            $this->app->response()->status(422);
            $this->app->render('products/form', [
                'product' => $product,
                'categories' => $this->activeCategories(),
                'errors' => $errors,
                'mode' => 'create',
            ]);
            return;
        }

        $now = date('Y-m-d H:i:s');
        $this->db->insert('products', [
            'category_id' => (int) $product['category_id'],
            'name' => $product['name'],
            'description' => $product['description'],
            'price' => (float) $product['price'],
            'stock' => (int) $product['stock'],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->app->redirect($this->productsUrl());
    }

    /**
     * @param string|int $id
     */
    public function edit($id): void
    {
        $product = $this->findActiveProduct((int) $id);
        if ($product === null) {
            $this->app->halt(404, 'Produit introuvable');
            return;
        }

        $this->app->render('products/form', [
            'product' => $this->productToFormData($product),
            'categories' => $this->activeCategories(),
            'errors' => [],
            'mode' => 'edit',
        ]);
    }

    /**
     * @param string|int $id
     */
    public function update($id): void
    {
        $id = (int) $id;
        $existing = $this->findActiveProduct($id);
        if ($existing === null) {
            $this->app->halt(404, 'Produit introuvable');
            return;
        }

        $product = $this->readProductInput();
        $product['id'] = $id;
        $errors = $this->validateProduct($product);

        if ($errors !== []) {
            $this->app->response()->status(422);
            $this->app->render('products/form', [
                'product' => $product,
                'categories' => $this->activeCategories(),
                'errors' => $errors,
                'mode' => 'edit',
            ]);
            return;
        }

        $this->db->update('products', [
            'category_id' => (int) $product['category_id'],
            'name' => $product['name'],
            'description' => $product['description'],
            'price' => (float) $product['price'],
            'stock' => (int) $product['stock'],
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = ? AND deleted_at IS NULL', [$id]);

        $this->app->redirect($this->productsUrl());
    }

    private function findActiveProduct(int $id): ?Collection
    {
        $product = $this->db->fetchRow(
            'SELECT p.*, c.name AS category_name
             FROM products p
             JOIN categories c ON c.id = p.category_id
             WHERE p.id = ? AND p.deleted_at IS NULL',
            [$id]
        );

        if ($product instanceof Collection) {
            return $product;
        }

        return null;
    }

    /**
     * @return array<int, Collection|array<string,mixed>>
     */
    private function activeCategories(): array
    {
        return $this->db->fetchAll(
            'SELECT id, name FROM categories WHERE deleted_at IS NULL ORDER BY name'
        );
    }

    /**
     * @return array{name:string,category_id:string,description:?string,price:string,stock:string}
     */
    private function emptyProduct(): array
    {
        return [
            'name' => '',
            'category_id' => '',
            'description' => '',
            'price' => '',
            'stock' => '0',
        ];
    }

    /**
     * @param Collection $product
     * @return array{id:int,name:string,category_id:string,description:?string,price:string,stock:string}
     */
    private function productToFormData(Collection $product): array
    {
        return [
            'id' => (int) ($product['id'] ?? 0),
            'name' => (string) ($product['name'] ?? ''),
            'category_id' => (string) ($product['category_id'] ?? ''),
            'description' => $product['description'] !== null ? (string) $product['description'] : null,
            'price' => (string) ($product['price'] ?? ''),
            'stock' => (string) ($product['stock'] ?? '0'),
        ];
    }

    /**
     * @return array{name:string,category_id:string,description:?string,price:string,stock:string}
     */
    private function readProductInput(): array
    {
        $data = $this->app->request()->data;

        return [
            'name' => trim((string) ($data->name ?? '')),
            'category_id' => trim((string) ($data->category_id ?? '')),
            'description' => $this->nullableString($data->description ?? null),
            'price' => str_replace(',', '.', trim((string) ($data->price ?? ''))),
            'stock' => trim((string) ($data->stock ?? '')),
        ];
    }

    /**
     * @param mixed $value
     */
    private function nullableString($value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));
        if ($trimmed === '') {
            return null;
        }

        return $trimmed;
    }

    /**
     * @param array{name:string,category_id:string,description:?string,price:string,stock:string,id?:int} $product
     * @return array<string,string>
     */
    private function validateProduct(array $product): array
    {
        $errors = [];

        if ($product['name'] === '') {
            $errors['name'] = 'Le nom est obligatoire.';
        } elseif (mb_strlen($product['name']) > 150) {
            $errors['name'] = 'Le nom est trop long (150 caractères max.).';
        }

        if ($product['category_id'] === '') {
            $errors['category_id'] = 'La catégorie est obligatoire.';
        } elseif (!ctype_digit($product['category_id']) || (int) $product['category_id'] < 1) {
            $errors['category_id'] = 'La catégorie sélectionnée est invalide.';
        } else {
            $category = $this->db->fetchRow(
                'SELECT id FROM categories WHERE id = ? AND deleted_at IS NULL',
                [(int) $product['category_id']]
            );
            if ($category === null) {
                $errors['category_id'] = 'La catégorie sélectionnée est introuvable.';
            }
        }

        if ($product['price'] === '') {
            $errors['price'] = 'Le prix est obligatoire.';
        } elseif (!is_numeric($product['price'])) {
            $errors['price'] = 'Le prix doit être un nombre.';
        } elseif ((float) $product['price'] < 0) {
            $errors['price'] = 'Le prix ne peut pas être négatif.';
        }

        if ($product['stock'] === '') {
            $errors['stock'] = 'Le stock est obligatoire.';
        } elseif (filter_var($product['stock'], FILTER_VALIDATE_INT) === false) {
            $errors['stock'] = 'Le stock doit être un nombre entier.';
        } elseif ((int) $product['stock'] < 0) {
            $errors['stock'] = 'Le stock ne peut pas être négatif.';
        }

        if ($product['description'] !== null && mb_strlen($product['description']) > 1000) {
            $errors['description'] = 'La description est trop longue (1000 caractères max.).';
        }

        return $errors;
    }

    private function productsUrl(): string
    {
        $baseUrl = (string) $this->app->get('flight.base_url');

        return rtrim($baseUrl, '/') . '/produits';
    }
}
