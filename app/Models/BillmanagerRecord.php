<?php

namespace App\Models;

class BillmanagerRecord extends Model
{
    public const SERVICE_TASKS = 'service_tasks';

    protected $table = 'billmanager_records';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['payload'];

    protected $casts = ['payload' => 'encrypted:array'];

    public static function tablesVisibleTo(User $user): array
    {
        $groups = [
            'admin.tickets.view' => ['tickets', 'ticket_messages', 'ticket_mail_references', 'ticket_notes', 'ticket_history', 'ticket_attachments', 'ticket_authors'],
            'admin.users.view' => ['users', 'accounts', 'profiles', 'credential_migration_events'],
            'admin.invoices.view' => ['payments', 'invoices', 'invoiceitems', 'subaccounts', 'expenses', 'expense_changes', 'expense_payments', 'invoice_history', 'invoiceitem_history', 'payment_history', 'payment_refunds', 'invoiceitem_expenses', 'invoiceitem_payments', 'profiles', 'company_profiles', 'countries', 'currencies'],
            'admin.services.view' => ['items', 'addons', 'itemparams', 'pricelists', 'prices', 'pricelistprices', 'fixedprices', 'fixedpricesprice', 'itemtypes', 'discounts', 'discountprices', 'provider_bindings', 'provider_observations', self::SERVICE_TASKS],
        ];
        $tables = [];
        foreach ($groups as $permission => $names) {
            if ($user->hasPermission($permission)) {
                $tables = array_merge($tables, $names);
            }
        }

        return $tables;
    }
}
