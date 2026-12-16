<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A reservation can be paid in parts with different methods (e.g. the
 * deposit by transfer and the rest in cash): each part is a payment, with
 * its own "Facturada". The reservation keeps the total agreed when it's
 * señada. What was already loaded moves to one payment per reservation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reservation_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('method')->nullable();
            // Facturada: null = not invoiced yet. Who and when, for control.
            $table->timestamp('invoiced_at')->nullable()->index();
            $table->foreignId('invoiced_by_id')->nullable()->constrained('users');
            $table->timestamps();
        });

        Schema::table('reservations', function (Blueprint $table) {
            $table->decimal('total_amount', 12, 2)->nullable()->after('payment_status');
        });

        DB::statement(<<<'SQL'
            INSERT INTO payments (reservation_id, amount, method, invoiced_at, invoiced_by_id, created_at, updated_at)
            SELECT id, amount, payment_method, invoiced_at, invoiced_by_id, created_at, updated_at
            FROM reservations
            WHERE amount IS NOT NULL AND amount > 0 AND payment_status <> 'pending'
            SQL);

        Schema::table('reservations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('invoiced_by_id');
            $table->dropColumn(['amount', 'payment_method', 'invoiced_at']);
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->decimal('amount', 12, 2)->nullable()->after('payment_status');
            $table->string('payment_method')->nullable()->after('amount');
            $table->timestamp('invoiced_at')->nullable()->index()->after('payment_method');
            $table->foreignId('invoiced_by_id')->nullable()->after('invoiced_at')->constrained('users');
        });

        // Back to one amount per reservation: the sum, with the first method.
        // Done in PHP so it runs the same on any database.
        DB::table('payments')->orderBy('id')->get()->groupBy('reservation_id')
            ->each(function ($payments, $reservationId) {
                $allInvoiced = $payments->every(fn ($payment) => $payment->invoiced_at !== null);

                DB::table('reservations')->where('id', $reservationId)->update([
                    'amount' => $payments->sum('amount'),
                    'payment_method' => $payments->first()->method,
                    'invoiced_at' => $allInvoiced ? $payments->max('invoiced_at') : null,
                    'invoiced_by_id' => $allInvoiced ? $payments->max('invoiced_by_id') : null,
                ]);
            });

        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn('total_amount');
        });

        Schema::dropIfExists('payments');
    }
};
