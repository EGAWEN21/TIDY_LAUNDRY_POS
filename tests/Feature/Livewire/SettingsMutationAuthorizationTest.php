<?php

namespace Tests\Feature\Livewire;

use App\Livewire\Settings\FileTools;
use App\Livewire\Settings\FinancialYearSettings;
use App\Livewire\Settings\MailSettings;
use App\Livewire\Settings\MasterSetting;
use App\Livewire\Settings\SmsSettings;
use App\Livewire\Settings\ThemeSettings;
use App\Livewire\Settings\Translations\CreateTranslations;
use App\Livewire\Settings\Translations\EditTranslations;
use App\Livewire\Settings\WhatsappSettings;
use App\Models\FinancialYear;
use App\Models\Permission;
use App\Models\Translation;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserRolePermission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\TestCase;

class SettingsMutationAuthorizationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_configuration_writes_recheck_permission_after_mount(): void
    {
        $cases = [
            [MasterSetting::class, 'setting_master', 'save'],
            [MailSettings::class, 'setting_mail', 'save'],
            [WhatsappSettings::class, 'setting_master', 'save'],
            [SmsSettings::class, 'setting_sms', 'save'],
            [ThemeSettings::class, 'setting_theme', 'save'],
            [FileTools::class, 'setting_file_tools', 'save'],
        ];

        foreach ($cases as [$componentClass, $permission, $method]) {
            $user = $this->createStaff([$permission]);
            $component = Livewire::actingAs($user)->test($componentClass);
            $this->removePermission($user, $permission);
            $component->call($method)->assertForbidden();
        }
    }

    public function test_financial_year_update_rechecks_permission_and_locks_target(): void
    {
        $user = $this->createStaff(['setting_financial_year']);
        $first = FinancialYear::create([
            'year' => '2030',
            'starting_date' => '2030-01-01',
            'ending_date' => '2030-12-31',
        ]);
        $second = FinancialYear::create([
            'year' => '2031',
            'starting_date' => '2031-01-01',
            'ending_date' => '2031-12-31',
        ]);
        $component = Livewire::actingAs($user)
            ->test(FinancialYearSettings::class)
            ->call('edit', $first->id)
            ->set('year', 'Forged');

        try {
            Livewire::actingAs($user)
                ->test(FinancialYearSettings::class)
                ->call('edit', $first->id)
                ->set('edit_year_id', $second->id);

            $this->fail('A locked financial-year target accepted substitution.');
        } catch (CannotUpdateLockedPropertyException $exception) {
            $this->assertSame('edit_year_id', $exception->property);
        }

        $this->removePermission($user, 'setting_financial_year');
        $component->call('update')->assertForbidden();
        $this->assertSame('2030', $first->fresh()->year);
    }

    public function test_translation_writes_recheck_permissions_and_edit_target_is_locked(): void
    {
        $translation = Translation::create([
            'name' => 'Authorization Translation',
            'data' => ['save' => 'Save'],
            'is_active' => 1,
            'default' => 0,
            'is_rtl' => 0,
        ]);
        $other = Translation::create([
            'name' => 'Other Translation',
            'data' => ['save' => 'Other'],
            'is_active' => 1,
            'default' => 0,
            'is_rtl' => 0,
        ]);

        $creator = $this->createStaff(['translation_create']);
        $createComponent = Livewire::actingAs($creator)->test(CreateTranslations::class);
        $this->removePermission($creator, 'translation_create');
        $createComponent->call('save')->assertForbidden();

        $editor = $this->createStaff(['translation_edit']);
        $editComponent = Livewire::actingAs($editor)
            ->test(EditTranslations::class, ['id' => $translation->id])
            ->set('name', 'Unauthorized Translation');

        try {
            Livewire::actingAs($editor)
                ->test(EditTranslations::class, ['id' => $translation->id])
                ->set('current_id', $other->id);

            $this->fail('A locked translation target accepted substitution.');
        } catch (CannotUpdateLockedPropertyException $exception) {
            $this->assertSame('current_id', $exception->property);
        }

        $this->removePermission($editor, 'translation_edit');
        $editComponent->call('save')->assertForbidden();
        $this->assertSame('Authorization Translation', $translation->fresh()->name);
    }

    private function createStaff(array $permissionNames): User
    {
        $role = UserRole::forceCreate(['name' => 'Settings Role '.Str::uuid()]);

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
            'name' => 'Settings Staff',
            'email' => Str::uuid().'@example.com',
            'password' => bcrypt('password'),
            'user_type' => 2,
            'role_id' => $role->id,
            'is_active' => 1,
        ]);
    }

    private function removePermission(User $user, string $permissionName): void
    {
        UserRolePermission::where('role_id', $user->role_id)
            ->where('permission_name', $permissionName)
            ->delete();
    }
}
