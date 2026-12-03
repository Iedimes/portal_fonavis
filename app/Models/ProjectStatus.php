<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Brackets\Media\HasMedia\ProcessMediaTrait;
use Brackets\Media\HasMedia\AutoProcessMediaTrait;
use Brackets\Media\HasMedia\HasMediaCollectionsTrait;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\HasMedia;
use Brackets\Media\HasMedia\HasMediaThumbsTrait;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use OwenIt\Auditing\Auditable as AuditableTrait;
use App\Traits\ResolvesStatusUser;

class ProjectStatus extends Model implements HasMedia, AuditableContract
{
    use ProcessMediaTrait;
    use AutoProcessMediaTrait;
    use HasMediaCollectionsTrait;
    use HasMediaThumbsTrait;
    use AuditableTrait;
    use ResolvesStatusUser;
    //
    protected $table = 'project_status';

    protected $fillable = ['project_id','stage_id','user_id','record'];
    protected $with = ['imagen', 'getStage'];

    /*public function getDateFormat()
    {
        return 'Y-d-m H:i:s.v';
    }*/
    public function imagen()
    {
        return $this->hasMany(Medium::class, 'model_id', 'id')
            ->whereIn('model_type', [self::class, ProjectStatusF::class]);

    }

    public function getStage() {
        return $this->hasOne('App\Models\Stage','id','stage_id');
    }

    public function getUser() {
        return $this->hasOne('App\Models\AdminUser','id','user_id')->withTrashed();
    }

    function registerMediaCollections(): void
    {
        $this->addMediaCollection('gallery')
            //->accepts('image/*')
            ->maxFilesize(1024 * 1024 * 30)
            ->maxNumberOfFiles(5);
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        /*$this->addMediaConversion('detail_hd')
            ->width(1920)
            ->height(1080)
            ->performOnCollections('gallery');*/
        $this->autoRegisterThumb200();
    }


}
