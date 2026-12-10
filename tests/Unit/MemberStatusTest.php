<?php

namespace Tests\Unit;

use App\Models\Member;
use Illuminate\Database\Eloquent\SoftDeletes;
use PHPUnit\Framework\TestCase;

class MemberStatusTest extends TestCase
{
    public function test_active_member(): void
    {
        $member = new Member(['status' => Member::STATUS_ACTIVE]);

        $this->assertTrue($member->isActive());
        $this->assertSame('نشط', $member->statusLabel());
    }

    public function test_inactive_member(): void
    {
        $member = new Member(['status' => Member::STATUS_INACTIVE]);

        $this->assertFalse($member->isActive());
        $this->assertSame('معطّل', $member->statusLabel());
    }

    public function test_member_uses_soft_deletes(): void
    {
        $this->assertContains(
            SoftDeletes::class,
            class_uses_recursive(Member::class),
        );
    }
}
