<?php

namespace DatabaseLayer\Tests;

require_once __DIR__ . '/../autoload.php';

use DatabaseLayer\Schema\Table;
use DatabaseLayer\Schema\Column;
use DatabaseLayer\Schema\Index;
use DatabaseLayer\Schema\ForeignKey;

return [
    'categories' => Table::create('categories')
        ->columns([
            Column::id('id'),
            Column::string('name', 100)->notNull()->unique(),
            Column::string('slug', 100)->notNull()->unique(),
            Column::text('description')->nullable(),
            Column::boolean('is_active')->default(true),
            ...Column::timestamps()
        ])
        ->indexes([
            Index::create(['slug'])->unique(),
            Index::create(['is_active'])
        ]),

    'products' => Table::create('products')
        ->columns([
            Column::id('id'),
            Column::string('name', 200)->notNull(),
            Column::string('sku', 50)->unique()->notNull(),
            Column::text('description')->nullable(),
            Column::decimal('price', 10, 2)->notNull(),
            Column::decimal('sale_price', 10, 2)->nullable(),
            Column::int('stock_quantity')->default(0),
            Column::boolean('in_stock')->default(false),
            Column::bigInt('category_id')->unsigned()->notNull(),
            ...Column::timestamps()
        ])
        ->indexes([
            Index::create(['sku'])->unique(),
            Index::create(['name']),
            Index::create(['price']),
            Index::create(['in_stock']),
            Index::create(['category_id'])
        ])
        ->foreignKeys([
            ForeignKey::create('category_id')
                ->references('categories', 'id')
                ->onDelete('RESTRICT')
                ->onUpdate('CASCADE')
                ->name('fk_products_category_id')
        ]),

    'product_images' => Table::create('product_images')
        ->columns([
            Column::id('id'),
            Column::bigInt('product_id')->unsigned()->notNull(),
            Column::string('image_url', 500)->notNull(),
            Column::int('sort_order')->default(0),
            Column::boolean('is_primary')->default(false),
            ...Column::timestamps()
        ])
        ->indexes([
            Index::create(['product_id']),
            Index::create(['sort_order']),
            Index::create(['is_primary'])
        ])
        ->foreignKeys([
            ForeignKey::create('product_id')
                ->references('products', 'id')
                ->onDelete('CASCADE')
                ->onUpdate('CASCADE')
                ->name('fk_product_images_product_id')
        ]),

    'orders' => Table::create('orders')
        ->columns([
            Column::id('id'),
            Column::bigInt('user_id')->unsigned()->notNull(),
            Column::decimal('total_amount', 10, 2)->notNull(),
            Column::string('status', 50)->notNull(),
            ...Column::timestamps()
        ])
        ->indexes([
            Index::create(['user_id']),
            Index::create(['status'])
        ])
        ->foreignKeys([
            ForeignKey::create('user_id')
                ->references('users', 'id')
                ->onDelete('CASCADE')
                ->onUpdate('CASCADE')
                ->name('fk_orders_user_id')
        ])
];
