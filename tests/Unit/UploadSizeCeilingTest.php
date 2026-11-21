<?php declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';

/**
 * Unit tests: upload size ceilings.
 *
 * PHP ini sizes are written in shorthand ("2G", "512M"). Casting those to an
 * integer yields the number of gigabytes/megabytes, not bytes — which used
 * to turn a 2 GiB server limit into a 2-byte one and reject every upload
 * with "That file exceeds the 0 MB limit."
 */
#[CoversNothing]
final class UploadSizeCeilingTest extends TestCase
{
    public function testIniShorthandSizesAreConvertedToBytes(): void
    {
        $this->assertSame(2147483648, ini_size_to_bytes('2G'));
        $this->assertSame(2147483648, ini_size_to_bytes('2g'));
        $this->assertSame(536870912, ini_size_to_bytes('512M'));
        $this->assertSame(8388608, ini_size_to_bytes('8M'));
        $this->assertSame(8192, ini_size_to_bytes('8K'));
        $this->assertSame(1099511627776, ini_size_to_bytes('1T'));
        $this->assertSame(1234, ini_size_to_bytes('1234'));
    }

    public function testUnusableIniValuesReportZeroInsteadOfGuessing(): void
    {
        $this->assertSame(0, ini_size_to_bytes(''));
        $this->assertSame(0, ini_size_to_bytes(null));
        $this->assertSame(0, ini_size_to_bytes('not-a-size'));
        $this->assertSame(0, ini_size_to_bytes('12X'));
    }

    public function testCallerLimitIsHonouredAndCappedByTheServerLimit(): void
    {
        $requested = 10 * 1024 * 1024;
        $ceiling   = upload_size_ceiling($requested);

        $this->assertLessThanOrEqual($requested, $ceiling);

        $postMax = ini_size_to_bytes((string)ini_get('post_max_size'));
        if ($postMax > 0) {
            $this->assertSame(min($requested, $postMax), $ceiling);
        }
    }

    public function testCeilingIsNeverTheTwoByteShorthandBug(): void
    {
        // Regression guard: "(int) '2G'" is 2, which rejected every upload.
        $ceiling = upload_size_ceiling();
        $this->assertGreaterThan(1024 * 1024, $ceiling);
        $this->assertLessThanOrEqual(
            ini_size_to_bytes((string)ini_get('upload_max_filesize')) ?: 8 * 1024 * 1024,
            $ceiling
        );
    }
}
