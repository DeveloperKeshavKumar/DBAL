<?php
// schema.php - Fixed version
use DatabaseLayer\Schema\Table;
use DatabaseLayer\Schema\Column;
use DatabaseLayer\Schema\Index;
use DatabaseLayer\Schema\ForeignKey;

return [
    'users' => Table::create('users')
        ->columns([
            Column::id('id'),
            Column::string('name', 150)->notNull(),
            Column::string('email', 320)->unique()->notNull(),
            Column::timestamp('email_verified_at')->nullable(),
            Column::string('password')->notNull(),
            Column::string('remember_token', 100)->nullable(),
            ...Column::timestamps()
        ])
        ->indexes([
            Index::create(['email'])->unique(),
            Index::create(['name'])
        ]),
    
    'posts' => Table::create('posts')
        ->columns([
            Column::id('id'),
            Column::string('title')->notNull(),
            Column::text('content')->nullable(),
            Column::bigInt('user_id')->notNull(),
            Column::boolean('published')->default(false),
            // Column::int('views')->default(0),
            // ...Column::timestamps()
        ])
        ->indexes([
            Index::create(['user_id']),
            Index::create(['published'])
        ])
        ->foreignKeys([
            ForeignKey::create('user_id')
                ->references('users', 'id')
                ->onDelete('CASCADE')
                ->onUpdate('CASCADE')
        ])
];
