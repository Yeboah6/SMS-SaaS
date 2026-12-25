<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 11: inventory of books and school supplies that the school stocks, sells or issues to students — not a
 * library (nothing is lent or returned). Stock changes only through an append-only movement ledger written in the
 * same transaction as the change, with the item row locked; supporting documents of expenses and purchases are kept
 * privately per school.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('description')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique(['school_id', 'name']);
            $table->unique(['id', 'school_id']);
        });

        Schema::create('inventory_items', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('inventory_category_id');
            $table->string('name', 150);
            $table->string('sku', 40);
            $table->string('description', 500)->nullable();
            $table->string('unit', 30)->default('piece');
            $table->decimal('purchase_price', 14, 2)->default(0);
            $table->decimal('selling_price', 14, 2)->default(0);
            // Weighted average cost of the units in stock (four decimals so repeated averaging does not drift).
            $table->decimal('average_cost', 14, 4)->default(0);
            // Changed only together with an inventory_stock_movements row, with this row locked.
            $table->unsignedInteger('quantity_on_hand')->default(0);
            $table->unsignedInteger('minimum_stock')->default(0);
            $table->unsignedInteger('reorder_level')->default(0);
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('status', 20)->default('active');
            $table->string('image_path')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['school_id', 'sku']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'status']);
            $table->foreign(['inventory_category_id', 'school_id'])->references(['id', 'school_id'])->on('inventory_categories')->restrictOnDelete();
            $table->foreign(['supplier_id', 'school_id'])->references(['id', 'school_id'])->on('suppliers')->restrictOnDelete();
        });

        // Stock bought from a supplier. Stock only increases when the purchase is received.
        Schema::create('inventory_purchases', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('reference', 40);
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->date('purchase_date');
            $table->string('supplier_invoice_number', 60)->nullable();
            // draft | received | cancelled
            $table->string('status', 20)->default('draft');
            $table->char('currency', 3);
            $table->decimal('total_cost', 14, 2)->default(0);
            $table->string('notes', 1000)->nullable();
            // The expense recorded for this purchase when it was received (optional).
            $table->unsignedBigInteger('expense_id')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'reference']);
            $table->unique(['id', 'school_id']);
            $table->index(['school_id', 'purchase_date']);
            $table->foreign(['supplier_id', 'school_id'])->references(['id', 'school_id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['expense_id', 'school_id'])->references(['id', 'school_id'])->on('expenses')->restrictOnDelete();
        });

        Schema::create('inventory_purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('inventory_purchase_id');
            $table->unsignedBigInteger('inventory_item_id');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 14, 2);
            $table->decimal('line_total', 14, 2);
            $table->timestamps();

            $table->unique(['inventory_purchase_id', 'inventory_item_id'], 'inventory_purchase_items_unique');
            $table->index(['school_id', 'inventory_item_id']);
            $table->foreign(['inventory_purchase_id', 'school_id'])->references(['id', 'school_id'])->on('inventory_purchases')->restrictOnDelete();
            $table->foreign(['inventory_item_id', 'school_id'])->references(['id', 'school_id'])->on('inventory_items')->restrictOnDelete();
        });

        // A sale (or issue against the student's account) of items to a student. Every sale has a sale invoice in the
        // student's account; an immediate payment is a fee payment allocated to it.
        Schema::create('inventory_sales', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->string('reference', 40);
            $table->unsignedBigInteger('student_id');
            $table->date('sale_date');
            $table->char('currency', 3);
            $table->decimal('subtotal', 14, 2);
            $table->decimal('discount_amount', 14, 2)->default(0);
            $table->decimal('total', 14, 2);
            // completed | voided
            $table->string('status', 20)->default('completed');
            $table->unsignedBigInteger('fee_invoice_id');
            $table->unsignedBigInteger('fee_payment_id')->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('sold_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['school_id', 'reference']);
            $table->unique(['id', 'school_id']);
            $table->unique('fee_invoice_id');
            $table->index(['school_id', 'sale_date']);
            $table->index(['school_id', 'student_id']);
            $table->foreign(['student_id', 'school_id'])->references(['id', 'school_id'])->on('students')->restrictOnDelete();
            $table->foreign(['fee_invoice_id', 'school_id'])->references(['id', 'school_id'])->on('fee_invoices')->restrictOnDelete();
            $table->foreign(['fee_payment_id', 'school_id'])->references(['id', 'school_id'])->on('fee_payments')->restrictOnDelete();
        });

        Schema::create('inventory_sale_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('inventory_sale_id');
            $table->unsignedBigInteger('inventory_item_id');
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 14, 2);
            // Average cost per unit when sold (cost of goods sold).
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('line_total', 14, 2);
            $table->timestamps();

            $table->unique(['inventory_sale_id', 'inventory_item_id']);
            $table->index(['school_id', 'inventory_item_id']);
            $table->foreign(['inventory_sale_id', 'school_id'])->references(['id', 'school_id'])->on('inventory_sales')->restrictOnDelete();
            $table->foreign(['inventory_item_id', 'school_id'])->references(['id', 'school_id'])->on('inventory_items')->restrictOnDelete();
        });

        // Append-only stock ledger: every change of quantity_on_hand, with the quantities before and after.
        Schema::create('inventory_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('inventory_item_id');
            // purchase | sale | sale_void | damaged | lost | correction | returned | other
            $table->string('type', 20);
            $table->integer('quantity');
            $table->unsignedInteger('quantity_before');
            $table->unsignedInteger('quantity_after');
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('average_cost_after', 14, 4);
            $table->unsignedBigInteger('inventory_purchase_id')->nullable();
            $table->unsignedBigInteger('inventory_sale_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamps();

            $table->index(['school_id', 'inventory_item_id', 'occurred_at'], 'inventory_movements_item_index');
            $table->index(['school_id', 'type', 'occurred_at'], 'inventory_movements_type_index');
            $table->foreign(['inventory_item_id', 'school_id'])->references(['id', 'school_id'])->on('inventory_items')->restrictOnDelete();
            $table->foreign(['inventory_purchase_id', 'school_id'], 'inventory_movements_purchase_foreign')->references(['id', 'school_id'])->on('inventory_purchases')->restrictOnDelete();
            $table->foreign(['inventory_sale_id', 'school_id'], 'inventory_movements_sale_foreign')->references(['id', 'school_id'])->on('inventory_sales')->restrictOnDelete();
        });

        // Receipts, invoices and other evidence for an expense or a purchase, on the private school disk.
        Schema::create('finance_attachments', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('school_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('expense_id')->nullable();
            $table->unsignedBigInteger('inventory_purchase_id')->nullable();
            $table->string('title', 150);
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['school_id', 'expense_id']);
            $table->index(['school_id', 'inventory_purchase_id']);
            $table->foreign(['expense_id', 'school_id'])->references(['id', 'school_id'])->on('expenses')->restrictOnDelete();
            $table->foreign(['inventory_purchase_id', 'school_id'])->references(['id', 'school_id'])->on('inventory_purchases')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('finance_attachments');
        Schema::dropIfExists('inventory_stock_movements');
        Schema::dropIfExists('inventory_sale_items');
        Schema::dropIfExists('inventory_sales');
        Schema::dropIfExists('inventory_purchase_items');
        Schema::dropIfExists('inventory_purchases');
        Schema::dropIfExists('inventory_items');
        Schema::dropIfExists('inventory_categories');
    }
};
