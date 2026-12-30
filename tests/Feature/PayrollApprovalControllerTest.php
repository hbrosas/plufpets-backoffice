<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\PayrollFiling;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PayrollApprovalControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_from_approvals(): void
    {
        $this->get('/backoffice/staff/approvals')->assertRedirect(route('login'));
    }

    public function test_employee_without_staff_access_cannot_review_filings(): void
    {
        $employee = Employee::factory()->create();
        $filing = PayrollFiling::factory()->create();

        $this->actingAsEmployee($employee)
            ->get('/backoffice/staff/approvals')
            ->assertForbidden();

        $this->actingAsEmployee($employee)
            ->put('/backoffice/staff/approvals/'.$filing->id, ['status' => 'approved'])
            ->assertForbidden();
    }

    public function test_manager_approves_and_rejects_pending_filings(): void
    {
        $manager = Employee::factory()->create([
            'name' => 'Hazel Brosas',
            'role_id' => Role::factory()->withPermissions(['staff.manage']),
        ]);
        $pending = PayrollFiling::factory()->create();
        $approved = PayrollFiling::factory()->overtime()->create(['status' => 'approved']);

        $this->actingAsEmployee($manager)
            ->get('/backoffice/staff/approvals')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Staff/Approvals/Index')
                ->where('filters.tab', 'pending')
                ->has('filings.data', 1)
                ->where('filings.data.0.id', $pending->id));

        $this->actingAsEmployee($manager)
            ->put('/backoffice/staff/approvals/'.$pending->id, [
                'status' => 'approved',
                'review_note' => 'Covered',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('payroll_filings', [
            'id' => $pending->id,
            'status' => 'approved',
            'reviewed_by_name' => 'Hazel Brosas',
            'review_note' => 'Covered',
        ]);

        $this->actingAsEmployee($manager)
            ->put('/backoffice/staff/approvals/'.$approved->id, ['status' => 'rejected'])
            ->assertNotFound();
    }

    public function test_guest_is_redirected_from_bulk_review(): void
    {
        $this->post('/backoffice/staff/approvals/bulk')->assertRedirect(route('login'));
    }

    public function test_employee_without_staff_access_cannot_bulk_review_filings(): void
    {
        $employee = Employee::factory()->create();
        $filing = PayrollFiling::factory()->create();

        $this->actingAsEmployee($employee)
            ->post('/backoffice/staff/approvals/bulk', [
                'ids' => [$filing->id],
                'status' => 'approved',
            ])
            ->assertForbidden();
    }

    public function test_manager_bulk_approves_selected_pending_filings(): void
    {
        $manager = Employee::factory()->create([
            'name' => 'Hazel Brosas',
            'role_id' => Role::factory()->withPermissions(['staff.manage']),
        ]);
        $first = PayrollFiling::factory()->create();
        $second = PayrollFiling::factory()->overtime()->create();
        $untouched = PayrollFiling::factory()->overnight()->create();

        $this->actingAsEmployee($manager)
            ->from('/backoffice/staff/approvals')
            ->post('/backoffice/staff/approvals/bulk', [
                'ids' => [$first->id, $second->id],
                'status' => 'approved',
                'review_notes' => [
                    $first->id => 'Covered',
                    $second->id => '  ',
                ],
            ])
            ->assertRedirect('/backoffice/staff/approvals')
            ->assertSessionHas('status', '2 filings approved.');

        $this->assertDatabaseHas('payroll_filings', [
            'id' => $first->id,
            'status' => 'approved',
            'reviewed_by_name' => 'Hazel Brosas',
            'review_note' => 'Covered',
        ]);
        $this->assertDatabaseHas('payroll_filings', [
            'id' => $second->id,
            'status' => 'approved',
            'reviewed_by_name' => 'Hazel Brosas',
            'review_note' => null,
        ]);
        $this->assertDatabaseHas('payroll_filings', [
            'id' => $untouched->id,
            'status' => 'pending',
        ]);
    }

    public function test_manager_bulk_rejects_selected_pending_filings(): void
    {
        $manager = Employee::factory()->create([
            'name' => 'Hazel Brosas',
            'role_id' => Role::factory()->withPermissions(['staff.manage']),
        ]);
        $first = PayrollFiling::factory()->create();
        $second = PayrollFiling::factory()->cashAdvance()->create();

        $this->actingAsEmployee($manager)
            ->from('/backoffice/dashboard')
            ->post('/backoffice/staff/approvals/bulk', [
                'ids' => [$first->id, $second->id],
                'status' => 'rejected',
            ])
            ->assertRedirect('/backoffice/dashboard')
            ->assertSessionHas('status', '2 filings rejected.');

        $this->assertDatabaseHas('payroll_filings', [
            'id' => $first->id,
            'status' => 'rejected',
            'reviewed_by_name' => 'Hazel Brosas',
        ]);
        $this->assertDatabaseHas('payroll_filings', [
            'id' => $second->id,
            'status' => 'rejected',
            'reviewed_by_name' => 'Hazel Brosas',
        ]);
    }

    public function test_bulk_review_requires_at_least_one_request(): void
    {
        $manager = Employee::factory()->create([
            'role_id' => Role::factory()->withPermissions(['staff.manage']),
        ]);

        $this->actingAsEmployee($manager)
            ->from('/backoffice/staff/approvals')
            ->post('/backoffice/staff/approvals/bulk', [
                'ids' => [],
                'status' => 'approved',
            ])
            ->assertRedirect('/backoffice/staff/approvals')
            ->assertSessionHasErrors(['ids' => 'Choose a request.']);
    }

    public function test_bulk_review_of_already_reviewed_filings_is_not_found(): void
    {
        $manager = Employee::factory()->create([
            'role_id' => Role::factory()->withPermissions(['staff.manage']),
        ]);
        $approved = PayrollFiling::factory()->create(['status' => 'approved']);

        $this->actingAsEmployee($manager)
            ->post('/backoffice/staff/approvals/bulk', [
                'ids' => [$approved->id],
                'status' => 'rejected',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('payroll_filings', [
            'id' => $approved->id,
            'status' => 'approved',
        ]);
    }
}
