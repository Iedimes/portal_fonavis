<?php

namespace App\Models;


use Brackets\AdminAuth\Activation\Contracts\CanActivate as CanActivateContract;
use Brackets\AdminAuth\Activation\Traits\CanActivate;
use Brackets\AdminAuth\Notifications\ResetPassword;
use Brackets\Media\HasMedia\AutoProcessMediaTrait;
use Brackets\Media\HasMedia\HasMediaCollectionsTrait;
use Brackets\Media\HasMedia\HasMediaThumbsTrait;
use Brackets\Media\HasMedia\ProcessMediaTrait;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Spatie\Image\Exceptions\InvalidManipulation;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Traits\HasRoles;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use OwenIt\Auditing\Auditable as AuditableTrait;

/**
 * @property mixed first_name
 * @property mixed last_name
 */
class AdminUser extends Authenticatable implements CanActivateContract, HasMedia, AuditableContract
{
    use Notifiable;
    use CanActivate;
    use SoftDeletes;
    use HasRoles;
    use AutoProcessMediaTrait;
    use HasMediaCollectionsTrait;
    use HasMediaThumbsTrait;
    use ProcessMediaTrait;
    use AuditableTrait;

    protected $auditExclude = [
        'password',
        'remember_token',
    ];

    protected static function booted()
    {
        // En Craftable, ActivationService escucha 'eloquent.created' y retorna false si la activación
        // está desactivada en config, cancelando la propagación de eventos para observers posteriores.
        // Mediante saved() garantizamos que la auditoría de creación de AdminUser se registre siempre.
        static::saved(function ($model) {
            if ($model->wasRecentlyCreated) {
                (new \OwenIt\Auditing\AuditableObserver())->created($model);
            }
        });
    }

    protected $fillable = [
        'email',
        'password',
        'first_name',
        'last_name',
        'activated',
        'forbidden',
        'language',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected $dates = [
        'created_at',
        'updated_at',
        'deleted_at',
        'last_login_at',
    ];

    protected $appends = ['full_name', 'resource_url'];
    //protected $with = ['rol_app'];

    public const SIMULATED_DEPENDENCY_SESSION_KEY = 'dgti_simulated_dependency_id';

    /**
     * Cache por petición de la dependencia simulada para evitar consultas repetidas en vistas.
     *
     * @var array<int, \App\Models\Dependency|null>
     */
    protected static $simulatedDependencyCache = [];

    public function rol_app()
    {
        return $this->belongsTo('App\Models\AdminUsersDependency', 'id', 'admin_user_id');
    }

    /**
     * Devuelve el registro real de dependencia en BD sin aplicar simulación de sesión.
     */
    public function realRolApp(): ?AdminUsersDependency
    {
        return $this->getRelationValue('rol_app');
    }

    /**
     * Devuelve el ID de dependencia real en BD.
     */
    public function realDependencyId(): ?int
    {
        $real = $this->realRolApp();

        return $real ? (int) $real->dependency_id : null;
    }

    /**
     * Indica si el usuario pertenece realmente a DGTI (7) en la base de datos.
     */
    public function isRealDgti(): bool
    {
        return $this->realDependencyId() === 7;
    }

    /**
     * Indica si el usuario DGTI está visualizando temporalmente otra dependencia en sesión.
     */
    public function isSimulatingDependency(): bool
    {
        $real = $this->realRolApp();

        return $real !== null && $this->shouldUseSimulatedDependency($real);
    }

    /**
     * Accessor transparente: para el usuario DGTI autenticado con simulación activa en sesión,
     * devuelve una copia en memoria con la dependencia simulada sin modificar la BD.
     */
    public function getRolAppAttribute()
    {
        $real = $this->realRolApp();

        if (!$real) {
            return null;
        }

        if ($this->shouldUseSimulatedDependency($real)) {
            $simulatedId = (int) session(self::SIMULATED_DEPENDENCY_SESSION_KEY);
            $simulated = clone $real;
            $simulated->dependency_id = $simulatedId;

            if (!array_key_exists($simulatedId, self::$simulatedDependencyCache)) {
                self::$simulatedDependencyCache[$simulatedId] = Dependency::find($simulatedId);
            }
            $simulated->setRelation('dependencia', self::$simulatedDependencyCache[$simulatedId]);

            return $simulated;
        }

        return $real;
    }

    protected function shouldUseSimulatedDependency($real): bool
    {
        if ((int) $real->dependency_id !== 7) {
            return false;
        }

        if (app()->runningInConsole() || !app()->bound('request') || !request()->hasSession()) {
            return false;
        }

        $simulatedId = session(self::SIMULATED_DEPENDENCY_SESSION_KEY);
        if (empty($simulatedId) || (int) $simulatedId === 7) {
            return false;
        }

        $guard = Auth::guard(config('admin-auth.defaults.guard', 'admin'));
        if (!$guard->hasUser()) {
            return false;
        }

        return (int) $guard->id() === (int) $this->getKey();
    }

    /* ************************ ACCESSOR ************************* */

    /**
     * Resource url to generate edit
     *
     * @return UrlGenerator|string
     */
    public function getResourceUrlAttribute(): string
    {
        return url('/admin/admin-users/' . $this->getKey());
    }

    /**
     * Full name for admin user
     *
     * @return string
     */
    public function getFullNameAttribute(): string
    {
        return $this->first_name . ' ' . $this->last_name;
    }

    /**
     * Get url of avatar image
     *
     * @return string|null
     */
    public function getAvatarThumbUrlAttribute(): ?string
    {
        return $this->getFirstMediaUrl('avatar', 'thumb_150') ?: null;
    }

    /**
     * Send the password reset notification.
     *
     * @param string $token
     * @return void
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(app(ResetPassword::class, ['token' => $token]));
    }

    /* ************************ MEDIA ************************ */

    /**
     * Register media collections
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('avatar')
            ->accepts('image/*');
    }

    /**
     * Register media conversions
     *
     * @param Media|null $media
     * @throws InvalidManipulation
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        $this->autoRegisterThumb200();

        $this->addMediaConversion('thumb_75')
            ->width(75)
            ->height(75)
            ->fit('crop', 75, 75)
            ->optimize()
            ->performOnCollections('avatar')
            ->nonQueued();

        $this->addMediaConversion('thumb_150')
            ->width(150)
            ->height(150)
            ->fit('crop', 150, 150)
            ->optimize()
            ->performOnCollections('avatar')
            ->nonQueued();
    }

    /**
     * Auto register thumb overridden
     */
    public function autoRegisterThumb200(): void
    {
        $this->getMediaCollections()->filter->isImage()->each(function ($mediaCollection) {
            $this->addMediaConversion('thumb_200')
                ->width(200)
                ->height(200)
                ->fit('crop', 200, 200)
                ->optimize()
                ->performOnCollections($mediaCollection->getName())
                ->nonQueued();
        });
    }

    /* ************************ RELATIONS ************************ */
}
