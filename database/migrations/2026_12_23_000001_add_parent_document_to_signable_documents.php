<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The signed document a change order changes: the agreement, or the change
 * order before it. Null on agreements and proposals. Additive, no backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signable_documents', function (Blueprint $table) {
            $table->foreignId('parent_document_id')->nullable()->after('kind')->constrained('signable_documents')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('signable_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_document_id');
        });
    }
};
