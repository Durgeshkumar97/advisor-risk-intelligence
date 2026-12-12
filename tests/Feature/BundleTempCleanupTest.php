<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * AssembleBundleZip builds the bundle, which holds every client's report, in
 * the system temp directory. A killed worker leaves it there.
 */
class BundleTempCleanupTest extends TestCase
{
    public function test_an_old_temporary_bundle_is_removed_and_recent_or_unrelated_files_are_not(): void
    {
        $temp = sys_get_temp_dir().DIRECTORY_SEPARATOR;
        $old = $temp.Str::uuid().'-bundle.zip';
        $recent = $temp.Str::uuid().'-bundle.zip';
        $unrelated = $temp.'another-program-'.uniqid().'-bundle.zip';

        try {
            foreach ([$old, $recent, $unrelated] as $file) {
                file_put_contents($file, 'x');
            }
            touch($old, time() - 7200);
            touch($unrelated, time() - 7200);

            Artisan::call('portfolio:cleanup-temp-dirs', ['--dry-run' => true]);
            $this->assertFileExists($old);

            Artisan::call('portfolio:cleanup-temp-dirs');

            $this->assertFileDoesNotExist($old);
            $this->assertFileExists($recent);
            $this->assertFileExists($unrelated);
        } finally {
            array_map(fn (string $file) => @unlink($file), [$old, $recent, $unrelated]);
        }
    }
}
