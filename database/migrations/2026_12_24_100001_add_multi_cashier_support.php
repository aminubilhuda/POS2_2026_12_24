<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('terminals', function (Blueprint $table) {
            $table->id();
            $table->string('code', 16)->unique(); // K1, K2, K3
            $table->string('name', 80);
            $table->string('device_id', 64)->nullable()->unique();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('scope_key', 80)->unique();
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();
        });

        Schema::table('shifts', function (Blueprint $table) {
            $table->foreignId('terminal_id')->nullable()->after('user_id')->constrained('terminals')->nullOnDelete();
            $table->index(['terminal_id', 'closed_at']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('terminal_id')->nullable()->after('shift_id')->constrained('terminals')->nullOnDelete();
            $table->index(['terminal_id', 'status']);
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('terminal_id')->nullable()->after('shift_id')->constrained('terminals')->nullOnDelete();
        });

        Schema::table('returns', function (Blueprint $table) {
            $table->foreignId('terminal_id')->nullable()->after('shift_id')->constrained('terminals')->nullOnDelete();
        });

        Schema::table('receivable_payments', function (Blueprint $table) {
            $table->foreignId('terminal_id')->nullable()->after('shift_id')->constrained('terminals')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('receivable_payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('terminal_id');
        });
        Schema::table('returns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('terminal_id');
        });
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('terminal_id');
        });
        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex(['terminal_id', 'status']);
            $table->dropConstrainedForeignId('terminal_id');
        });
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropIndex(['terminal_id', 'closed_at']);
            $table->dropConstrainedForeignId('terminal_id');
        });

        Schema::dropIfExists('document_sequences');
        Schema::dropIfExists('terminals');
    }
};
