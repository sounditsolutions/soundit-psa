<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A recurring profile line can count a SET of licence types instead of
 * exactly one (card peem3qD2, PR3, option B4-a). One row per (line, role,
 * licence type):
 *
 *  - role 'count': the set a Per License Type or Per Reseller License Type
 *    line counts (today the line's license_type_id);
 *  - role 'usage': an Overage line's usage set (usage_license_type_id);
 *  - role 'base':  an Overage line's base set (base_license_type_id).
 *
 * Billing sums purchased licence quantity across the set, the same unit it
 * sums for one type today. A seat held under two types in one set counts
 * twice; the invoice line's staff audit text shows the per-type breakdown so
 * the overlap is visible.
 *
 * The data step backfills every line to a set of one from the three legacy
 * columns, so every existing line counts exactly what it counted before. It
 * is idempotent (a row that exists is never inserted twice). The legacy
 * columns are never touched here. The app's row writer,
 * RecurringInvoiceProfileLine::writeLicenseTypeSetRows(), does not write
 * them either; keeping each column equal to the set's first member is the
 * caller's job. The profile form and the pricing tool save
 * legacyColumnsForSets() beside it, and DevDataSeeder writes sets of one
 * read from the columns it just saved. The billing:preview-snapshot control
 * adds a member without updating the column, inside a transaction it always
 * rolls back. A line with no rows
 * for a role reads its legacy column
 * (RecurringInvoiceProfileLine::licenseTypeSet()).
 *
 * Rollback: down() drops the table. Lines go back to their legacy column, the
 * set's first member, so a line whose set has two or more types then counts
 * only the first. Check for such lines before rolling back.
 */
return new class extends Migration
{
    private const TABLE = 'recurring_invoice_profile_line_license_types';

    /** role => legacy column on recurring_invoice_profile_lines */
    private const LEGACY = [
        'count' => 'license_type_id',
        'usage' => 'usage_license_type_id',
        'base' => 'base_license_type_id',
    ];

    public function up(): void
    {
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('profile_line_id');
            $table->enum('role', array_keys(self::LEGACY));
            $table->unsignedBigInteger('license_type_id');
            $table->timestamps();

            // Explicit short names: the generated ones exceed MariaDB's 64
            // characters on this table name.
            $table->unique(['profile_line_id', 'role', 'license_type_id'], 'rpl_license_types_line_role_type_unique');
            $table->index('license_type_id', 'rpl_license_types_type_index');
            $table->foreign('profile_line_id', 'rpl_license_types_line_foreign')
                ->references('id')->on('recurring_invoice_profile_lines')->cascadeOnDelete();
            // RESTRICT: a licence type in a set cannot be deleted out from
            // under the line, so a set never shrinks silently.
            $table->foreign('license_type_id', 'rpl_license_types_type_foreign')
                ->references('id')->on('license_types')->restrictOnDelete();
        });

        $this->backfill();
    }

    /**
     * Every line to a set of one, from its legacy column. INSERT ... SELECT
     * guarded by NOT EXISTS, so running it again inserts nothing.
     */
    private function backfill(): void
    {
        $now = now()->format('Y-m-d H:i:s');

        foreach (self::LEGACY as $role => $column) {
            DB::statement(
                'INSERT INTO '.self::TABLE.' (profile_line_id, role, license_type_id, created_at, updated_at) '
                .'SELECT l.id, ?, l.'.$column.', ?, ? FROM recurring_invoice_profile_lines l '
                .'WHERE l.'.$column.' IS NOT NULL '
                .'AND NOT EXISTS (SELECT 1 FROM '.self::TABLE.' p WHERE p.profile_line_id = l.id AND p.role = ? AND p.license_type_id = l.'.$column.')',
                [$role, $now, $now, $role],
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
