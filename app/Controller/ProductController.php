<?php

declare(strict_types=1);

namespace App\Controller;

use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;
use flight\util\Collection;

class ProductController
{
    private const PER_PAGE = 10;

    /** @var Engine */
    private $app;

    /** @var SimplePdo */
    private $db;

    /** @var Session|null */
    private $session;

    /**
     * @param Engine $app
     */
    public function __construct(Engine $app, SimplePdo $db, ?Session $session = null)
    {
        $this->app = $app;
        $this->db = $db;
        $this->session = $session;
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
            'first' => $total === 0 ? 0 : $offset + 1,
            'last' => min($offset + self::PER_PAGE, $total),
            'flash' => $this->pullFlash(),
        ]);
    }

    /**
     * @param string|int $id
     */
    public function show($id): void
    {
        $product = $this->findActiveProduct((int) $id);
        if ($product === null) {
            $this->notFound((int) $id);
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
        $this->db->insert('products', $this->productColumns($product) + [
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->flash('Produit enregistré.');
        $this->app->redirect($this->productsUrl());
    }

    /**
     * @param string|int $id
     */
    public function edit($id): void
    {
        $product = $this->findActiveProduct((int) $id);
        if ($product === null) {
            $this->notFound((int) $id);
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
            $this->notFound($id);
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

        $this->db->update(
            'products',
            $this->productColumns($product) + ['updated_at' => date('Y-m-d H:i:s')],
            'id = ? AND deleted_at IS NULL',
            [$id]
        );

        $this->flash('Produit mis à jour.');
        $this->app->redirect($this->productsUrl());
    }

    /**
     * Validated form data converted to column values.
     *
     * @param array{name:string,category_id:string,description:?string,price:string,stock:string,id?:int} $data
     * @return array{category_id:int,name:string,description:?string,price:float,stock:int}
     */
    private function productColumns(array $data): array
    {
        return [
            'category_id' => (int) $data['category_id'],
            'name' => $data['name'],
            'description' => $data['description'],
            'price' => (float) $data['price'],
            'stock' => (int) $data['stock'],
        ];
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
            'name' => $this->inputString($data->name ?? null),
            'category_id' => $this->inputString($data->category_id ?? null),
            'description' => $this->nullableString($data->description ?? null),
            'price' => str_replace(',', '.', $this->inputString($data->price ?? null)),
            'stock' => $this->inputString($data->stock ?? null),
        ];
    }

    /** @param mixed $value */
    private function inputString($value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
    }

    /**
     * @param mixed $value
     */
    private function nullableString($value): ?string
    {
        $trimmed = $this->inputString($value);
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
        } elseif (!preg_match('/^[0-9]{1,10}(?:\.[0-9]{1,2})?$/D', $product['price'])) {
            $errors['price'] = 'Le prix doit être positif ou nul, avec au maximum 2 décimales et 10 chiffres avant la virgule.';
        }

        if ($product['stock'] === '') {
            $errors['stock'] = 'Le stock est obligatoire.';
        } elseif (filter_var($product['stock'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 2147483647]]) === false) {
            $errors['stock'] = 'Le stock doit être un nombre entier.';
        } elseif ((int) $product['stock'] < 0) {
            $errors['stock'] = 'Le stock ne peut pas être négatif.';
        }

        if ($product['description'] !== null && mb_strlen($product['description']) > 1000) {
            $errors['description'] = 'La description est trop longue (1000 caractères max.).';
        }

        return $errors;
    }

    private function notFound(int $id): void
    {
        $this->app->response()->status(404);
        $this->app->render('errors/not_found', [
            'message' => "Le produit n° {$id} n’existe pas ou a été supprimé. Le lien est peut-être erroné.",
            'back_path' => 'produits',
            'back_label' => 'Retour à la liste des produits',
            'section' => 'products',
        ]);
    }

    private function flash(string $message): void
    {
        if ($this->session !== null) {
            $this->session->set('products_flash', $message);
        }
    }

    private function pullFlash(): ?string
    {
        if ($this->session === null) {
            return null;
        }
        $message = $this->session->get('products_flash');
        if ($message === null) {
            return null;
        }
        $this->session->delete('products_flash');

        return is_string($message) ? $message : null;
    }

    private function productsUrl(): string
    {
        $baseUrl = (string) $this->app->get('flight.base_url');

        return rtrim($baseUrl, '/') . '/produits';
    }
}
