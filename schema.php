<?php
// schema.php - Updated version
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
            Column::bigInt('user_id')->unsigned()->notNull(),
            Column::boolean('published')->default(false),
            Column::int('views')->default(0), // NEW: Added views column
            ...Column::timestamps() // FIXED: Added timestamps
        ])
        ->indexes([
            Index::create(['user_id']),
            Index::create(['published']),
            Index::create(['views']) // NEW: Index on views
        ])
        ->foreignKeys([
            ForeignKey::create('user_id')
                ->references('users', 'id')
                ->onDelete('CASCADE')
                ->onUpdate('CASCADE')
                ->name('fk_posts_user_id')
        ]),

    // NEW: Comments table
    'comments' => Table::create('comments')
        ->columns([
            Column::id('id'),
            Column::text('content')->notNull(),
            Column::bigInt('user_id')->unsigned()->notNull(),
            Column::bigInt('post_id')->unsigned()->notNull(),
            ...Column::timestamps()
        ])
        ->indexes([
            Index::create(['user_id']),
            Index::create(['post_id']),
            Index::create(['created_at'])
        ])
        ->foreignKeys([
            ForeignKey::create('user_id')
                ->references('users', 'id')
                ->onDelete('CASCADE')
                ->onUpdate('CASCADE')
                ->name('fk_comments_user_id'),
            ForeignKey::create('post_id')
                ->references('posts', 'id')
                ->onDelete('CASCADE')
                ->onUpdate('CASCADE')
        ])
];
