<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Role;
use App\Models\SettingCompany;
use App\Models\User;
use App\Schemas\RoleSchema;
use Illuminate\Console\Command;

class GenerateDuitkuToAllCompany extends Command
{
    protected $signature = 'generate:setting-duitku-to-all-company';

    protected $description = 'Generate Duitku settings for all companies (field yang sudah ada tidak diubah).';

    public function handle()
    {
        $adminRole = Role::where('name', RoleSchema::ADMIN)->first();
        $rootRole  = Role::where('name', RoleSchema::ROOT)->first();

        if (!$adminRole || !$rootRole) {
            $this->error('Admin or Root role not found.');
            return Command::FAILURE;
        }

        $menu   = 'duitku_internet_customer';
        $fields = [
            'merchant_code_duitku' => '',
            'api_key_duitku' => '',
            'environment_duitku' => 'sandbox',
            'expiry_period_duitku' => '1440',
        ];

        foreach (Company::all() as $company) {
            $user = User::where('company_id', $company->id)
                ->whereIn('role_id', [$rootRole->id, $adminRole->id])
                ->first();

            if (!$user) {
                $this->error("No Admin or Root user found for company {$company->name}.");
                continue;
            }

            $created = 0;
            foreach ($fields as $key => $value) {
                if (SettingCompany::byCompany($company->id)->where('field_title', $key)->exists()) {
                    continue;
                }

                $field = new SettingCompany();
                $field->menu        = $menu;
                $field->user_id     = $user->id;
                $field->field_title = $key;
                $field->field_value = $value;
                $field->save();
                $created++;
            }

            $this->info("Company '{$company->name}': {$created} field dibuat.");
        }

        return Command::SUCCESS;
    }
}
