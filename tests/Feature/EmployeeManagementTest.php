<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EmployeeManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_cannot_view_employees(): void
    {
        $this->get(route('employees.index'))->assertRedirect(route('login'));
        $this->get(route('departments.index'))->assertRedirect(route('login'));
    }

    public function test_non_admin_cannot_login_or_access_management_pages(): void
    {
        $user = User::factory()->create([
            'email' => 'user@example.com',
            'password' => Hash::make('password'),
            'is_admin' => false,
        ]);

        $this->post(route('login.attempt'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->actingAs($user)
            ->get(route('employees.index'))
            ->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_admin_can_login_and_logout(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin@example.com',
            'password' => Hash::make('password'),
            'is_admin' => true,
        ]);

        $this->post(route('login.attempt'), [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('employees.index'));
        $this->assertAuthenticatedAs($admin);

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_admin_seeder_creates_an_administrator_account(): void
    {
        $this->seed(AdminUserSeeder::class);

        $admin = User::where('email', env('ADMIN_EMAIL', 'admin@example.com'))->firstOrFail();

        $this->assertTrue($admin->is_admin);
        $this->assertTrue(Hash::check(env('ADMIN_PASSWORD', 'password'), $admin->password));
    }

    public function test_admin_can_list_and_create_employees(): void
    {
        $admin = User::factory()->create([
            'email' => 'admin@example.com',
            'is_admin' => true,
        ]);
        $department = Department::factory()->create([
            'name' => 'Quality Assurance',
            'code' => 'QA',
        ]);

        $this->actingAs($admin)
            ->get(route('employees.index'))
            ->assertOk()
            ->assertSee('Employees');

        $this->actingAs($admin)
            ->get(route('employees.create'))
            ->assertOk()
            ->assertSee('Employee Registration')
            ->assertSee('Quality Assurance');

        $this->actingAs($admin)
            ->post(route('employees.store'), [
                'name' => 'Anita Sharma',
                'email' => 'anita@example.com',
                'phone' => '9876543210',
                'date_of_birth' => '1994-05-12',
                'gender' => 'female',
                'address' => 'Kochi, Kerala',
                'department_id' => $department->id,
            ])
            ->assertRedirect(route('employees.index'));

        $this->assertDatabaseHas('employees', [
            'email' => 'anita@example.com',
            'department_id' => $department->id,
        ]);

        $this->actingAs($admin)
            ->get(route('employees.index', ['search' => 'Anita']))
            ->assertOk()
            ->assertSee('Anita Sharma')
            ->assertSee('Quality Assurance');
    }

    public function test_employee_form_validation_rejects_invalid_values(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Department::factory()->create();

        $this->actingAs($admin)
            ->post(route('employees.store'), [
                'name' => 'Invalid Employee',
                'email' => 'invalid@example.com',
                'phone' => '123',
                'date_of_birth' => now()->addDay()->toDateString(),
                'gender' => 'unknown',
                'address' => 'Some address',
                'department_id' => 999999,
            ])
            ->assertSessionHasErrors(['date_of_birth', 'gender', 'department_id']);

        $this->assertDatabaseMissing('employees', ['email' => 'invalid@example.com']);
    }

    public function test_admin_can_view_update_and_delete_employee(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $department = Department::factory()->create();
        $employee = Employee::factory()->create(['department_id' => $department->id]);

        $this->actingAs($admin)
            ->get(route('employees.show', $employee))
            ->assertOk()
            ->assertSee($employee->name);

        $this->actingAs($admin)
            ->put(route('employees.update', $employee), [
                'name' => 'Updated Employee',
                'email' => $employee->email,
                'phone' => '5551234567',
                'date_of_birth' => '1990-01-01',
                'gender' => 'other',
                'address' => 'Updated address',
                'department_id' => $department->id,
            ])
            ->assertRedirect(route('employees.index'));

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'name' => 'Updated Employee',
            'phone' => '5551234567',
        ]);

        $this->actingAs($admin)
            ->delete(route('employees.destroy', $employee))
            ->assertRedirect(route('employees.index'));
        $this->assertDatabaseMissing('employees', ['id' => $employee->id]);
    }

    public function test_employee_profile_photo_is_stored_on_create(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['is_admin' => true]);
        $department = Department::factory()->create();

        $this->actingAs($admin)
            ->post(route('employees.store'), [
                'name' => 'Photo Employee',
                'email' => 'photo@example.com',
                'phone' => '5551234567',
                'date_of_birth' => '1994-05-12',
                'gender' => 'female',
                'address' => 'Kochi, Kerala',
                'department_id' => $department->id,
                'profile_photo' => UploadedFile::fake()->image('employee.png'),
            ])
            ->assertRedirect(route('employees.index'));

        $employee = Employee::where('email', 'photo@example.com')->firstOrFail();
        $this->assertNotNull($employee->profile_photo);
        Storage::disk('public')->assertExists($employee->profile_photo);
    }

    public function test_admin_can_manage_departments_and_cannot_delete_a_department_in_use(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('departments.store'), [
                'name' => 'Human Resources',
                'code' => 'HR',
                'description' => 'People operations',
            ])
            ->assertRedirect(route('departments.index'));

        $department = Department::where('code', 'HR')->firstOrFail();
        $employee = Employee::factory()->create(['department_id' => $department->id]);

        $this->actingAs($admin)
            ->delete(route('departments.destroy', $department))
            ->assertRedirect()
            ->assertSessionHas('error');
        $this->assertDatabaseHas('departments', ['id' => $department->id]);

        $employee->delete();
        $this->actingAs($admin)
            ->put(route('departments.update', $department), [
                'name' => 'People Operations',
                'code' => 'PEOPLE',
                'description' => 'Updated description',
            ])
            ->assertRedirect(route('departments.index'));
        $this->assertDatabaseHas('departments', ['id' => $department->id, 'name' => 'People Operations']);

        $this->actingAs($admin)
            ->delete(route('departments.destroy', $department))
            ->assertRedirect(route('departments.index'));
        $this->assertDatabaseMissing('departments', ['id' => $department->id]);
    }

    public function test_employee_belongs_to_department(): void
    {
        $department = Department::factory()->create(['name' => 'Finance', 'code' => 'FIN2']);
        $employee = Employee::factory()->create(['department_id' => $department->id]);

        $this->assertTrue($employee->department->is($department));
        $this->assertTrue($department->employees->contains($employee));
    }
}
