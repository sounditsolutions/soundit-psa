<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The PSA rule ledger records BLOCK rules as well as allow rules, so every
 * row says which one it is.
 *
 * One ledger for both kinds, not a second table: the reaper, the removal
 * post-condition and the record states are the same for a block rule as for
 * an allow rule, and one table lets the allow/block conflict check read both
 * kinds in one place.
 *
 * NOT NULL with default 'allow': every row written before this column existed
 * was written by the allow verb, which was the only writer. Every query with
 * which a verb answers for, or removes, its own kind of rule is scoped to
 * that kind, so a block row is never answered for as an allow (or the
 * reverse). The conflict check deliberately reads the other kind's rows, and
 * the expiry job reads both kinds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mesh_allow_rules', function (Blueprint $table) {
            $table->string('kind', 10)->default('allow')->after('client_id');
            $table->index(['client_id', 'kind', 'sender']);
        });
    }

    /**
     * Refuses while any block row exists: dropping the column would turn every
     * block row into an allow row, and the allow verbs would then answer for
     * (and could remove) rules that block mail.
     */
    public function down(): void
    {
        $blocks = \Illuminate\Support\Facades\DB::table('mesh_allow_rules')->where('kind', 'block')->count();

        if ($blocks > 0) {
            throw new \RuntimeException(
                "Cannot roll back: {$blocks} mesh_allow_rules row(s) record BLOCK rules. "
                .'Without the kind column they would read as allow rules. Remove or archive them first; that is a decision for a human.'
            );
        }

        // On MariaDB/MySQL the foreign key on client_id needs an index whose
        // first column is client_id. The FK's own index was created implicitly
        // by InnoDB, and up()'s composite index replaced it (measured on
        // MariaDB 10.11: after up() SHOW CREATE TABLE no longer lists
        // mesh_allow_rules_client_id_foreign as a KEY), so dropping the
        // composite first fails with errno 1553. Restore the FK's index under
        // its original name, then drop the composite. Skipped where that
        // index still exists, and on drivers that need none (SQLite).
        $fkIndex = 'mesh_allow_rules_client_id_foreign';
        if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)
            && ! Schema::hasIndex('mesh_allow_rules', $fkIndex)) {
            Schema::table('mesh_allow_rules', function (Blueprint $table) use ($fkIndex) {
                $table->index(['client_id'], $fkIndex);
            });
        }

        Schema::table('mesh_allow_rules', function (Blueprint $table) {
            $table->dropIndex(['client_id', 'kind', 'sender']);
            $table->dropColumn('kind');
        });
    }
};
