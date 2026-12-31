<?php

declare(strict_types=1);

namespace Talea\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;

final class UsersListLayoutTest extends TestCase
{
    public function testUsersRoleSummaryCellAllowsWrappingInsteadOfForcingHorizontalOverflow(): void
    {
        $view = (string) file_get_contents(TALEA_SYSTEM . '/views/admin/users/list.php');
        $this->assertMatchesRegularExpression(
            '/<span class="cell-sub cell-wrap"/',
            $view,
            'Role summary in users list must wrap cleanly so table.listing does not overflow at 1280px'
        );
    }
}
