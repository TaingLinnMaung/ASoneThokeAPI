<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name');
            $table->boolean('is_enabled')->default(false);
            $table->timestamps();
        });
        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('seller_profile_id')->constrained('seller_profile')->restrictOnDelete();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->bigInteger('price_mmk')->default(0);
            $table->enum('status', ['draft', 'published', 'archived'])->default('draft');
            $table->timestampTz('first_published_at')->nullable();
            $table->timestampTz('blocked_at')->nullable();
            $table->timestamps();
            $table->unique(['seller_profile_id', 'slug']);
            $table->index(['category_id', 'status']);
        });
        Schema::create('product_assets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->enum('kind', ['video', 'file']);
            $table->string('storage_disk', 40);
            $table->string('storage_key', 512);
            $table->string('mime_type', 100);
            $table->bigInteger('size_bytes');
            $table->integer('sort_order')->default(0);
            $table->boolean('is_preview')->default(false);
            $table->enum('status', ['pending', 'ready', 'failed'])->default('pending');
            $table->string('failure_reason')->nullable();
            $table->timestampTz('uploaded_at')->nullable();
            $table->timestamps();
            $table->unique(['storage_disk', 'storage_key']);
            $table->index(['product_id', 'sort_order', 'id']);
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('buyer_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->bigInteger('amount_mmk');
            $table->enum('status', ['pending', 'paid', 'cancelled', 'refunded'])->default('pending');
            $table->uuid('checkout_key');
            $table->timestampTz('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['buyer_id', 'checkout_key']);
            $table->unique(['id', 'buyer_id', 'product_id'], 'orders_entitlement_identity');
            $table->index(['buyer_id', 'status']);
            $table->index(['product_id', 'status']);
        });
        DB::statement("CREATE UNIQUE INDEX orders_one_pending_per_product ON orders (buyer_id, product_id) WHERE status = 'pending'");
        Schema::create('product_accesses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('order_id')->unique();
            $table->foreign(['order_id', 'user_id', 'product_id'], 'access_order_identity')
                ->references(['id', 'buyer_id', 'product_id'])->on('orders')->restrictOnDelete();
            $table->timestampTz('granted_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'product_id']);
        });
        Schema::create('marketplace_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 60);
            $table->text('reason');
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('seller_profile_id')->nullable()->constrained('seller_profile')->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('product_access_id')->nullable()->constrained()->restrictOnDelete();
            $table->json('details')->nullable();
            $table->timestamps();
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE products ADD CONSTRAINT products_price_nonnegative CHECK (price_mmk >= 0)');
            DB::statement('ALTER TABLE product_assets ADD CONSTRAINT assets_values_nonnegative CHECK (size_bytes >= 0 AND sort_order >= 0)');
            DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_amount_nonnegative CHECK (amount_mmk >= 0)');
            DB::unprepared("CREATE OR REPLACE FUNCTION prevent_marketplace_audit_changes() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Marketplace audit records are append-only'; END; $$");
            DB::statement('CREATE TRIGGER marketplace_audits_immutable BEFORE UPDATE OR DELETE ON marketplace_audits FOR EACH ROW EXECUTE FUNCTION prevent_marketplace_audit_changes()');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_audits');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS prevent_marketplace_audit_changes()');
        }
        foreach (['product_accesses', 'orders', 'product_assets', 'products', 'categories'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
