<?php

namespace Tests\Feature\Vendors;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VendorMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_down_removes_only_the_vendor_schema_and_up_restores_it(): void
    {
        $columns = [
            'vendors' => ['id', 'name', 'what_we_buy', 'support_email', 'support_portal_url', 'account_number', 'relationship_owner_id', 'notes', 'is_active', 'created_at', 'updated_at'],
            'vendor_contacts' => ['id', 'vendor_id', 'name', 'email', 'phone', 'role', 'is_active', 'created_at', 'updated_at'],
            'ticket_vendor' => ['id', 'ticket_id', 'vendor_id', 'linked_by_user_id', 'linked_by_label', 'created_at', 'updated_at'],
        ];
        $emailColumns = Schema::getColumnListing('emails');
        $this->assertContains('vendor_id', $emailColumns);

        $vendorId = DB::table('vendors')->insertGetId(['name' => 'Example Backup Co.']);
        $emailId = DB::table('emails')->insertGetId([
            'graph_id' => 'example-1', 'from_address' => 'support@vendor.example', 'subject' => 'Example', 'received_at' => now(), 'vendor_id' => $vendorId,
        ]);

        $migration = require database_path('migrations/2026_12_22_210000_create_vendor_tables.php');
        $migration->down();

        foreach (array_keys($columns) as $table) {
            $this->assertFalse(Schema::hasTable($table), $table);
        }
        $this->assertSame(array_values(array_diff($emailColumns, ['vendor_id'])), Schema::getColumnListing('emails'));
        $this->assertDatabaseHas('emails', ['id' => $emailId, 'subject' => 'Example']);

        $migration->up();

        foreach ($columns as $table => $expected) {
            $this->assertEqualsCanonicalizing($expected, Schema::getColumnListing($table));
        }
        $this->assertDatabaseHas('emails', ['id' => $emailId, 'vendor_id' => null]);
    }

    public function test_deleting_a_vendor_row_leaves_the_email_with_no_vendor(): void
    {
        $vendorId = DB::table('vendors')->insertGetId(['name' => 'Example Backup Co.']);
        $emailId = DB::table('emails')->insertGetId(['graph_id' => 'example-2', 'from_address' => 'support@vendor.example', 'subject' => 'Example', 'received_at' => now(), 'vendor_id' => $vendorId]);

        DB::table('vendors')->where('id', $vendorId)->delete();

        $this->assertDatabaseHas('emails', ['id' => $emailId, 'vendor_id' => null]);
    }
}
