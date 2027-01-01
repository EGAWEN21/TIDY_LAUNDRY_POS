<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Expense\ExpenseCategoryList;
use App\Livewire\Expense\ExpenseList;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Permission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class ExpenseMutationAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_list_access_does_not_permit_expense_or_category_creation(): void
    {
        $user = $this->createStaff(['expense_list', 'expense_category_list']);

        Livewire::actingAs($user)
            ->test(ExpenseList::class)
            ->call('store')
            ->assertForbidden();

        Livewire::actingAs($user)
            ->test(ExpenseCategoryList::class)
            ->call('store')
            ->assertForbidden();
    }

    public function test_expense_edit_cannot_target_another_users_expense(): void
    {
        $user = $this->createStaff(['expense_list', 'expense_edit']);
        $other = $this->createStaff([]);
        $expense = $this->createExpense($other);

        $this->expectException(ModelNotFoundException::class);

        Livewire::actingAs($user)
            ->test(ExpenseList::class)
            ->call('edit', $expense->id);
    }

    public function test_expense_delete_cannot_target_another_users_expense(): void
    {
        $user = $this->createStaff(['expense_list', 'expense_delete']);
        $other = $this->createStaff([]);
        $expense = $this->createExpense($other);

        try {
            Livewire::actingAs($user)
                ->test(ExpenseList::class)
                ->call('delete', $expense->id);

            $this->fail('A staff member deleted another user\'s expense.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(Expense::class, $exception->getModel());
        }

        $this->assertDatabaseHas('expenses', ['id' => $expense->id]);
    }

    public function test_expense_update_rechecks_permission_after_edit(): void
    {
        $user = $this->createStaff(['expense_list', 'expense_edit']);
        $expense = $this->createExpense($user);
        $component = Livewire::actingAs($user)
            ->test(ExpenseList::class)
            ->call('edit', $expense->id);

        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', 'expense_edit')
            ->delete();

        $component->call('update')->assertForbidden();
        $this->assertSame(25.0, (float) $expense->fresh()->expense_amount);
    }

    public function test_expense_edit_identity_is_locked(): void
    {
        $user = $this->createStaff(['expense_list', 'expense_edit']);
        $first = $this->createExpense($user);
        $second = $this->createExpense($user);

        try {
            Livewire::actingAs($user)
                ->test(ExpenseList::class)
                ->call('edit', $first->id)
                ->set('expense_id', $second->id);

            $this->fail('A locked expense target accepted substitution.');
        } catch (CannotUpdateLockedPropertyException $exception) {
            $this->assertSame('expense_id', $exception->property);
        }
    }

    public function test_category_edit_and_delete_cannot_target_another_users_category(): void
    {
        $user = $this->createStaff([
            'expense_category_list',
            'expense_category_edit',
            'expense_category_delete',
        ]);
        $other = $this->createStaff([]);
        $category = $this->createCategory($other);

        foreach (['edit', 'delete'] as $method) {
            try {
                Livewire::actingAs($user)
                    ->test(ExpenseCategoryList::class)
                    ->call($method, $category->id);

                $this->fail("A staff member invoked {$method} on another user's category.");
            } catch (ModelNotFoundException $exception) {
                $this->assertSame(ExpenseCategory::class, $exception->getModel());
            }
        }

        $this->assertDatabaseHas('expense_categories', ['id' => $category->id]);
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Expense Role '.Str::uuid()]);

        foreach ($permissionNames as $permissionName) {
            $permission = Permission::where('name', $permissionName)->firstOrFail();
            UserRolePermission::forceCreate([
                'name' => $permission->name,
                'permission_name' => $permission->name,
                'role_id' => $role->id,
                'permission_id' => $permission->id,
            ]);
        }

        return User::create([
            'name' => 'Expense Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }

    private function createCategory(User $owner): ExpenseCategory
    {
        $category = new ExpenseCategory();
        $category->expense_category_name = 'Category '.Str::random(8);
        $category->expense_category_type = 1;
        $category->created_by = $owner->id;
        $category->save();

        return $category;
    }

    private function createExpense(User $owner): Expense
    {
        $category = $this->createCategory($owner);
        $expense = new Expense();
        $expense->expense_date = now()->toDateString();
        $expense->expense_category_id = $category->id;
        $expense->expense_amount = 25;
        $expense->payment_mode = 1;
        $expense->tax_included = 0;
        $expense->created_by = $owner->id;
        $expense->save();

        return $expense;
    }
}
