<?php

declare(strict_types=1);

namespace App\Controller;

use App\Model\Category;
use App\Model\Product;
use App\Utils\FormValidation;
use App\Utils\Navigation;
use flight\database\SimplePdo;
use flight\Engine;
use flight\Session;

/**
 * Products: reads the request, validates it and renders the page.
 * Every database access goes through the Product and Category models.
 */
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
        $rawSearch = $this->app->request()->query['q'] ?? '';
        $search = is_string($rawSearch) ? trim($rawSearch) : '';
        $search = mb_substr($search, 0, 100);

        $rawCategory = $this->app->request()->query['category_id'] ?? '';

        $categoryId = filter_var(
            $rawCategory,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        $categoryId = $categoryId === false ? null : $categoryId;

        $rawStockMax = $this->app->request()->query['stock_max'] ?? '';

        $stockMax = filter_var(
            $rawStockMax,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]
        );

        $stockMax = $stockMax === false ? null : $stockMax;

        $rawSort = $this->app->request()->query['sort'] ?? 'id';

        $sort = is_string($rawSort)
            && array_key_exists($rawSort, Product::SORT_COLUMNS)
            ? $rawSort
            : 'id';

        $rawDirection = $this->app->request()->query['direction'] ?? 'desc';
        $direction = $rawDirection === 'asc' ? 'asc' : 'desc';

        $page = (int) ($this->app->request()->query['page'] ?? 1);
        if ($page < 1) {
            $page = 1;
        }

        $total = $this->products()->countActive($search, $categoryId, $stockMax);
        $totalPages = max(1, (int) ceil($total / self::PER_PAGE));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $offset = ($page - 1) * self::PER_PAGE;
        $products = $this->products()->activePage(
            self::PER_PAGE, 
            $offset, 
            $search, 
            $categoryId, 
            $sort, 
            $direction,
            $stockMax);

        $this->app->render('products/index', [
            'q' => $search,
            'products' => $this->forView($products),
            'page' => $page,
            'totalPages' => $totalPages,
            'total' => $total,
            'first' => $total === 0 ? 0 : $offset + 1,
            'last' => min($offset + self::PER_PAGE, $total),
            'flash' => $this->pullFlash(),
            'categories' => $this->activeCategories(),
            'category_id' => $categoryId,
            'stock_max' => $stockMax,
            'sort' => $sort,
            'direction' => $direction,
        ]);
    }

    /**
     * @param string|int $id
     */
    public function show($id): void
    {
        $product = $this->products()->activeByIdWithCategory((int) $id);
        if ($product === null) {
            $this->notFound((int) $id);
            return;
        }

        $this->app->render('products/show', [
            'product' => $product->toArray(),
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

        $record = $this->products();
        $this->fill($record, $product);
        $record->insert();

        $this->flash('Produit enregistré.');
        $this->app->redirect($this->productsUrl());
    }

    /**
     * @param string|int $id
     */
    public function edit($id): void
    {
        $product = $this->products()->activeById((int) $id);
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
        $record = $this->products()->activeById($id);
        if ($record === null) {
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

        $this->fill($record, $product);
        $record->save();

        $this->flash('Produit mis à jour.');
        $this->app->redirect($this->productsUrl());
    }

    /** A fresh model: ActiveRecord keeps query state, so each lookup starts clean. */
    private function products(): Product
    {
        return new Product($this->db);
    }

    /**
     * Copies validated form data onto the model.
     *
     * @param array{name:string,category_id:string,description:?string,price:string,stock:string,id?:int} $data
     */
    private function fill(Product $product, array $data): void
    {
        $product->category_id = (int) $data['category_id'];
        $product->name = $data['name'];
        $product->description = $data['description'];
        $product->price = (float) $data['price'];
        $product->stock = (int) $data['stock'];
    }

    /** @return list<array<string, mixed>> */
    private function activeCategories(): array
    {
        return $this->forView((new Category($this->db))->activeList());
    }

    /**
     * Views get plain arrays: Twig would otherwise call ActiveRecord's query
     * methods when a column is empty (product.description when it is NULL).
     *
     * @param list<Product>|list<Category> $records
     * @return list<array<string, mixed>>
     */
    private function forView(array $records): array
    {
        return array_map(static function ($record): array {
            return $record->toArray();
        }, $records);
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
     * @return array{id:int,name:string,category_id:string,description:?string,price:string,stock:string}
     */
    private function productToFormData(Product $product): array
    {
        return [
            'id' => (int) $product->id,
            'name' => (string) $product->name,
            'category_id' => (string) $product->category_id,
            'description' => $product->description,
            'price' => (string) $product->price,
            'stock' => (string) $product->stock,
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
        } elseif (FormValidation::length($product['name']) > 150) {
            $errors['name'] = 'Le nom est trop long (150 caractères max.).';
        }

        if ($product['category_id'] === '') {
            $errors['category_id'] = 'La catégorie est obligatoire.';
        } elseif (!ctype_digit($product['category_id']) || (int) $product['category_id'] < 1) {
            $errors['category_id'] = 'La catégorie sélectionnée est invalide.';
        } else {
            if (!(new Category($this->db))->activeExists((int) $product['category_id'])) {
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

        if ($product['description'] !== null && FormValidation::length($product['description']) > 1000) {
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

        $path = Navigation::returnPath('produits', $this->app->request()->data->return_to ?? ($this->session !== null ? $this->session->get('navigation.produits') : null));
        $this->app->response()->status(303);
        return rtrim($baseUrl, '/') . '/' . $path;
    }
}
