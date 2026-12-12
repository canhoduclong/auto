<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use App\Models\Customer;
use App\Models\MobileApiToken;
use App\Models\Team;
use App\Models\Warehouse;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    public const DASHBOARD_PRODUCT_PRICE_GRANT = 'edit_dashboard_product_prices_';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'short_name',
        'zalo_name',
        'job_title',
        'email',
        'phone',
        'password',
        'avatar',
        'google_id',
        'google_avatar',
        'email_verified_at',
        'warehouse_id',
        'team_id',
        'block_id',
        'department_id',
        'mobile_selected_role',
        'default_workspace',
        'default_role_id',
        'show_in_shipper_assignment',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'password' => 'hashed',
            'show_in_shipper_assignment' => 'boolean',
        ];
    }

    public function canViewAllMonitoringCustomers(): bool
    {
        return $this->isAdmin()
            || ($this->exists && Setting::enabled('view_all_monitoring_customers_'.$this->id));
    }

    public function canEditDashboardProductPrices(): bool
    {
        return $this->isAdmin()
            || ($this->exists && Setting::enabled(self::DASHBOARD_PRODUCT_PRICE_GRANT.$this->id));
    }

    public function defaultRole()
    {
        return $this->belongsTo(Role::class, 'default_role_id');
    }

    // có nhiều vai trò
    public function roles()
    {
        return $this->belongsToMany(Role::class);
    }

    public function managedAccounts()
    {
        return $this->belongsToMany(Account::class)
            ->withPivot('is_default')
            ->withTimestamps();
    }

    public function mobileApiTokens()
    {
        return $this->hasMany(MobileApiToken::class);
    }
    // có một vai trò (hỗ trợ string hoặc array)
    public static function hiddenTaskAssigneeIds(): array
    {
        return Setting::query()->where('key', 'like', 'task_assignee_hidden_%')
            ->get(['key', 'value'])->filter(fn ($setting) => preg_match('/^task_assignee_hidden_[0-9]+$/D', $setting->key) && in_array(strtolower(trim((string) $setting->value)), ['1', 'true', 'on', 'yes'], true))
            ->map(fn ($setting) => (int) substr($setting->key, strlen('task_assignee_hidden_')))->filter()->values()->all();
    }

    public function hasRole($role)
    {
        // Nếu $role là array, kiểm tra user có bất kỳ role nào không
        if (is_array($role)) {
            foreach ($role as $r) {
                if ($this->hasRole($r)) {
                    return true;
                }
            }
            return false;
        }
        
        // Nếu $role là string, kiểm tra chuẩn
        return $this->roles->contains(function ($assignedRole) use ($role) {
            return strcasecmp((string) $assignedRole->name, (string) $role) === 0;
        });
    }
    public function customer()
    {
        return $this->hasOne(Customer::class);
    }
    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function productVariantPreferences()
    {
        return $this->hasMany(UserProductVariantPreference::class);
    }

    public function orderAutoApprovalRules()
    {
        return $this->hasMany(OrderAutoApprovalRule::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function team()
    {
        return $this->belongsTo(Team::class);
    }

    public function block()
    {
        return $this->belongsTo(\App\Models\Block::class);
    }

    public function department()
    {
        return $this->belongsTo(\App\Models\Department::class);
    }

     //die( $permissionName);
    //$roles = $this->roles()->with('permissions')->get();
    //dd($roles->toArray()); // xem role nào đang có quyền gì
    // Kiểm tra xem người dùng có vai trò nào được gán quyền đó không
    
    public function hasPermission($permissionName)
    {
        return $this->roles()->whereHas('permissions', function($query) use ($permissionName) {
            $query->where('name', $permissionName);
        })->exists();
        
    } 
    public function isAdmin()
    {
        return $this->hasRole('admin');
    }

    public function canManageCustomerDebt(): bool
    {
        return $this->hasRole(['admin', 'account', 'accountant', 'accounting']);
    }

    public function isSalesFlowRole(): bool
    {
        return $this->hasRole('sale')
            || $this->hasRole('leader')
            || $this->hasRole('leader_sale')
            || $this->hasRole('sale_manager')
            || $this->hasRole('manager')
            || $this->hasRole('manager_sale');
    }

    public function canManageOrderAdjustments(): bool
    {
        return $this->hasRole([
            'leader',
            'leader_sale',
            'sale_manager',
            'manager',
            'manager_sale',
            'admin',
        ]);
    }

    public function canAccessSalesDailyFeatures(): bool
    {
        if ($this->hasRole('admin')) {
            return true;
        }

        $dynamicPermissions = [
            'work-reports.index',
            'pages.my_orders.daily_prices',
            'pages.my_orders.daily_inventories',
        ];

        foreach ($dynamicPermissions as $permissionName) {
            if ($this->hasPermission($permissionName)) {
                return true;
            }
        }

        // Backward compatibility for legacy role-only assignments.
        return $this->isSalesFlowRole();
    }

}
