<?php

namespace Tests\Feature;

use App\Models\Act;
use App\Models\CaseLaw;
use App\Models\Gazette;
use App\Models\LegalNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminBrowserAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_browser_lookups_require_an_admin_session(): void
    {
        $case = CaseLaw::create(['case_name' => 'Example case', 'content' => 'Example content']);
        $gazette = Gazette::create(['gazette_no' => '100', 'gazette_date' => '2025-01-01', 'title' => 'Example Gazette']);
        $act = Act::create(['gazette_id' => $gazette->getKey(), 'act_no' => 1, 'act_year' => 2025, 'title' => 'Example Act']);
        $node = LegalNode::create(['act_id' => $act->getKey(), 'node_type' => 'SECTION', 'node_no' => '1', 'text_content' => 'Example provision']);
        $caseUrl = route('admin.case-laws.details', $case);
        $nodeUrl = route('admin.nodes.law-path', $node);

        $this->getJson($caseUrl)->assertUnauthorized();
        $this->getJson($nodeUrl)->assertUnauthorized();

        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->getJson($caseUrl)->assertForbidden();
        $this->getJson($nodeUrl)->assertForbidden();

        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->getJson($caseUrl)->assertOk()->assertJsonPath('content', 'Example content');
        $this->getJson($nodeUrl)->assertOk()->assertJsonPath('ancestors.0.node_id', $node->getKey());
    }

    public function test_initial_admin_command_does_not_replace_an_existing_login(): void
    {
        $email = 'bootstrap@example.test';
        $password = 'local-test-password-only';
        $this->artisan('ludexora:bootstrap-admin')
            ->expectsQuestion('Administrator email', $email)
            ->expectsQuestion('Administrator name', 'Example Admin')
            ->expectsQuestion('New administrator password (16 or more characters)', $password)
            ->expectsQuestion('Confirm administrator password', $password)
            ->assertSuccessful();

        $user = User::where('email', $email)->sole();
        $this->assertTrue($user->is_admin);
        $this->assertTrue(Hash::check($password, $user->password));
        $this->artisan('ludexora:bootstrap-admin')
            ->expectsQuestion('Administrator email', $email)
            ->assertSuccessful();
        $this->assertSame($user->password, $user->fresh()->password);
    }
}
