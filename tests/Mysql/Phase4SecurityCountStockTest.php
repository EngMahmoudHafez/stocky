<?php

declare(strict_types=1);

namespace Tests\Mysql;

use App\Support\CountStockFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Stock-count sheets used to be written to public/images/count_stock with a
 * timestamp name, i.e. downloadable by anyone who guessed the second.
 */
class Phase4SecurityCountStockTest extends MysqlTestCase
{
    private array $b;

    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->b = $this->retailBasics();
        $this->stockedVariant($this->b['warehouse'], $this->b['unit'], 7);
    }

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            File::delete($path);
        }
        parent::tearDown();
    }

    private function branchUser(array $permissions, int $warehouseId): \App\Models\User
    {
        $user = $this->userWith($permissions);
        DB::table('user_warehouse')->insert(['user_id' => $user->id, 'warehouse_id' => $warehouseId]);

        return $user;
    }

    public function test_new_sheet_is_private_random_and_downloadable_with_permission(): void
    {
        $this->signIn($this->branchUser(['count_stock'], $this->b['warehouse']));
        $before = File::exists(public_path('images/count_stock')) ? count(File::files(public_path('images/count_stock'))) : 0;

        $this->postJson('/api/store_count_stock', ['date' => '2026-12-01', 'warehouse_id' => $this->b['warehouse']])->assertOk();

        $row = DB::table('count_stock')->latest('id')->first();
        $this->cleanup[] = CountStockFiles::privatePath($row->file_stock);
        $this->assertDoesNotMatchRegularExpression('/^stock_export_\d+\.xlsx$/', $row->file_stock);
        $this->assertFileExists(CountStockFiles::privatePath($row->file_stock));
        $this->assertStringStartsWith(storage_path('app'), CountStockFiles::privatePath($row->file_stock));
        $after = File::exists(public_path('images/count_stock')) ? count(File::files(public_path('images/count_stock'))) : 0;
        $this->assertSame($before, $after, 'nothing new under public/');

        $this->get("/api/count_stock/{$row->id}/download")->assertOk()->assertDownload();
    }

    public function test_download_needs_permission_and_warehouse_access(): void
    {
        $id = $this->sheet('stock_export_20261201000000.xlsx', legacy: false);

        $this->signIn($this->branchUser(['products_view'], $this->b['warehouse']));
        $this->get("/api/count_stock/{$id}/download")->assertForbidden();

        $this->signIn($this->branchUser(['count_stock'], $this->b['other']));
        $this->get("/api/count_stock/{$id}/download")->assertForbidden();

        $this->signIn($this->branchUser(['count_stock'], $this->b['warehouse']));
        $this->get("/api/count_stock/{$id}/download")->assertOk();
        $this->get('/api/count_stock/999999/download')->assertNotFound();
    }

    public function test_cannot_generate_a_sheet_for_another_branch(): void
    {
        $this->signIn($this->branchUser(['count_stock'], $this->b['other']));

        $this->postJson('/api/store_count_stock', ['date' => '2026-12-01', 'warehouse_id' => $this->b['warehouse']])->assertForbidden();
        $this->assertSame(0, DB::table('count_stock')->count());
    }

    public function test_old_public_sheet_is_moved_on_first_download(): void
    {
        $id = $this->sheet('stock_export_20261101000000.xlsx', legacy: true);
        $this->signIn($this->owner());

        $this->get("/api/count_stock/{$id}/download")->assertOk();

        $this->assertFileDoesNotExist(public_path('images/count_stock/stock_export_20261101000000.xlsx'));
        $this->assertFileExists(CountStockFiles::privatePath('stock_export_20261101000000.xlsx'));
    }

    public function test_artisan_command_moves_all_old_public_sheets(): void
    {
        $this->sheet('stock_export_20261001000000.xlsx', legacy: true);
        $this->sheet('stock_export_20261002000000.xlsx', legacy: true);

        $this->artisan('count-stock:move-private')->assertSuccessful();

        foreach (['stock_export_20261001000000.xlsx', 'stock_export_20261002000000.xlsx'] as $name) {
            $this->assertFileDoesNotExist(public_path('images/count_stock/'.$name));
            $this->assertFileExists(CountStockFiles::privatePath($name));
        }
        $this->artisan('count-stock:move-private')->assertSuccessful();   // idempotent
    }

    private function sheet(string $name, bool $legacy): int
    {
        $path = $legacy ? public_path('images/count_stock/'.$name) : CountStockFiles::privatePath($name);
        File::ensureDirectoryExists(dirname($path));
        File::put($path, 'xlsx');
        $this->cleanup[] = $path;
        $this->cleanup[] = CountStockFiles::privatePath($name);

        return (int) DB::table('count_stock')->insertGetId([
            'date' => '2026-12-01', 'warehouse_id' => $this->b['warehouse'], 'user_id' => $this->userWith([])->id,
            'file_stock' => $name, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
