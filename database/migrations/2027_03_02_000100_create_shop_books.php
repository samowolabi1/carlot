<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The seller's books (Sales Manager Pro): who cars are bought from and what is still owed to them, the shop's running
 * expenses, commissions for staff and outside agents, and cars sold on behalf of their owners (consignment).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('lot_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('phone', 20)->nullable(); // E.164
            $table->string('kind', 16); // importer, auction, dealer, private, workshop, agent, other
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->index(['lot_id', 'name']);
        });

        Schema::table('vehicle_costs', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            // What was still owed to the supplier when the cost was recorded (paid off with supplier payments).
            $table->unsignedBigInteger('owed')->default(0);
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('lot_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3)->default('NGN');
            $table->string('method', 16);
            $table->string('reference', 64)->nullable();
            $table->string('note', 500)->nullable();
            $table->date('paid_on');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason', 200)->nullable();
            $table->timestamps();

            $table->index(['lot_id', 'supplier_id']);
        });

        Schema::create('lot_expenses', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('lot_id')->constrained()->cascadeOnDelete();
            $table->string('category', 24);
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3)->default('NGN');
            $table->date('spent_on');
            $table->string('paid_to', 120)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('receipt_path')->nullable(); // private disk
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lot_id', 'spent_on']);
        });

        Schema::table('lot_members', function (Blueprint $table) {
            $table->string('commission_type', 16)->default('none'); // none, percent_sale, percent_profit, fixed
            $table->unsignedBigInteger('commission_value')->default(0); // basis points for percentages, kobo for fixed
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            // An outside agent (middleman) who brought the buyer, and what they are promised.
            $table->string('agent_name', 80)->nullable();
            $table->string('agent_phone', 20)->nullable();
            $table->unsignedBigInteger('agent_commission')->default(0);
        });

        Schema::create('commissions', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('lot_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sales_order_id')->constrained()->cascadeOnDelete();
            $table->string('payee_type', 8); // staff, agent
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('payee_name', 80);
            $table->string('payee_phone', 20)->nullable();
            $table->unsignedBigInteger('amount');
            $table->char('currency', 3)->default('NGN');
            $table->string('basis', 160)->nullable();
            $table->string('status', 8)->default('due'); // due, paid
            $table->timestamp('paid_at')->nullable();
            $table->string('paid_method', 16)->nullable();
            $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['sales_order_id', 'payee_type']);
            $table->index(['lot_id', 'status']);
        });

        Schema::create('consignments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('lot_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vehicle_id')->constrained()->cascadeOnDelete();
            $table->string('owner_name', 80);
            $table->string('owner_phone', 20)->nullable();
            $table->string('deal', 12); // fixed (owner gets an agreed amount) or commission (the seller keeps a share)
            $table->unsignedBigInteger('owner_amount')->default(0); // fixed deals, kobo
            $table->unsignedInteger('commission_rate')->default(0); // commission deals, basis points
            $table->char('currency', 3)->default('NGN');
            $table->date('agreed_on');
            $table->string('note', 500)->nullable();
            $table->string('status', 12)->default('active'); // active, sold, returned, paid_out
            $table->foreignId('sales_order_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('sale_amount')->nullable();
            $table->unsignedBigInteger('payout_amount')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->string('return_reason', 200)->nullable();
            $table->timestamp('paid_out_at')->nullable();
            $table->string('paid_method', 16)->nullable();
            $table->string('paid_reference', 64)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['lot_id', 'status']);
            $table->index(['vehicle_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consignments');
        Schema::dropIfExists('commissions');
        Schema::table('sales_orders', fn (Blueprint $table) => $table->dropColumn(['agent_name', 'agent_phone', 'agent_commission']));
        Schema::table('lot_members', fn (Blueprint $table) => $table->dropColumn(['commission_type', 'commission_value']));
        Schema::dropIfExists('lot_expenses');
        Schema::dropIfExists('supplier_payments');
        Schema::table('vehicle_costs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_id');
            $table->dropColumn('owed');
        });
        Schema::dropIfExists('suppliers');
    }
};
