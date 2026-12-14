<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->enum('status', ['active', 'suspended'])->default('active');
        });
        Schema::table('seller_profile', function (Blueprint $table): void {
            if (DB::getDriverName() === 'sqlite') {
                $table->enum('status', ['pending', 'active', 'suspend', 'reject'])->default('pending')->change();
            }
            $table->dropForeign(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->string('slug')->nullable()->unique();
        });
        DB::table('seller_profile')->orderBy('id')->chunkById(500, function ($profiles): void {
            foreach ($profiles as $profile) {
                DB::table('seller_profile')->where('id', $profile->id)->update(['slug' => 'seller-'.$profile->id]);
            }
        });
        Schema::table('seller_profile', function (Blueprint $table): void {
            if (DB::getDriverName() === 'sqlite') {
                $table->enum('status', ['pending', 'active', 'suspend', 'reject'])->default('pending')->change();
            }
            $table->string('slug')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        Schema::table('seller_profile', function (Blueprint $table): void {
            if (DB::getDriverName() === 'sqlite') {
                $table->enum('status', ['pending', 'active', 'suspend', 'reject'])->default('pending')->change();
            }
            $table->dropForeign(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->dropUnique(['slug']);
            $table->dropColumn('slug');
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('status'));
    }
};
