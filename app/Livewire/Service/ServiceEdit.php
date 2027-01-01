<?php

namespace App\Livewire\Service;

use Livewire\Attributes\Title;
use Livewire\Component;
use App\Models\Service;
use App\Models\ServiceDetail;
use File;
use App\Models\ServiceType;
use App\Models\Translation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\WithFileUploads;

class ServiceEdit extends Component
{
    use WithFileUploads;

    public $newIcon;
    #[Title('Service Edit')]
    public $services;
    public $files;
    public $imageicon;
    public $inputs = [];
    public $service_types;
    public $prices = [];
    public $servicetypes = [];
    public $inputi = 1;
    public $service_name;
    public $is_active = 1;
    public $service;
    #[Locked]
    public $service_id;
    public $lang;
    /* render the page */
    public function render()
    {
        return view('livewire.service.service-edit');
    }
    /* process before render */
    public function mount($id)
    {
        if (!\Illuminate\Support\Facades\Gate::allows('service_edit')) {
            abort(404);
        }
        $this->service_types = ServiceType::latest()->get();
        $this->loadIcons();
        $this->service = Service::where('id', $id)->first();
        $this->service_id = $this->service?->id;
        /* if service is not exist */
        if (!$this->service) {
            abort(404);
        }
        $details = ServiceDetail::where('service_id', $this->service->id)->get();
        foreach ($details as $row) {
            $this->add($this->inputi);
            $this->servicetypes[$this->inputi] = $row->service_type_id;
            $this->prices[$this->inputi] = $row->service_price;
        }
        $this->service_name = $this->service->service_name;
        $this->is_active = $this->service->is_active;
        $this->imageicon['path'] = $this->service->icon;
        if (session()->has('selected_language')) {   /* if session has selected language */
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            /* if session has no selected language */
            $this->lang = Translation::where('default', 1)->first();
        }
    }
    /* load icons */
    public function loadIcons()
    {
        $this->files = [];
        $files = File::files(public_path('assets/img/service-icons'));
        $i = 0;
        foreach ($files as $value) {
            $i++;
            $this->files[$i]['path'] = $value->getfilename();
        }
    }

    /* upload new Icon */
    public function uploadIcon()
    {
        Gate::authorize('service_edit');
        $this->validate([
            'newIcon' => 'required|image|max:1024', // max 1MB
        ]);

        $fileName = time() . '_' . $this->newIcon->getClientOriginalName();
        $path = public_path('assets/img/service-icons/' . $fileName);

        $manager = new \Intervention\Image\ImageManager(new \Intervention\Image\Drivers\Gd\Driver());
        $image = $manager->decodePath($this->newIcon->getRealPath());
        $image->scaleDown(150, 150);
        $image->save($path);

        $this->loadIcons();
        $this->newIcon = null;

        $this->dispatch('alert', ['type' => 'success', 'message' => 'Icon uploaded and resized successfully!']);
    }

    /* delete Icon */
    public function deleteIcon($filename)
    {
        Gate::authorize('service_edit');
        $filename = $this->existingIconFilename($filename);
        // Check if icon is in use
        if (Service::where('icon', $filename)->exists()) {
            $this->dispatch('alert', ['type' => 'error', 'message' => 'Cannot delete icon because it is assigned to an existing service.']);
            return;
        }

        $path = public_path('assets/img/service-icons/' . $filename);
        if (File::exists($path)) {
            File::delete($path);
        }

        $this->loadIcons();
        $this->dispatch('alert', ['type' => 'success', 'message' => 'Icon deleted successfully!']);
    }

    /* select the icon */
    public function selectIcon($data)
    {
        if (is_array($data) && isset($data['path'])) {
            $this->imageicon = $data;
        } else {
            // It's from Iconify or array index
            if (isset($this->files[$data])) {
                $this->imageicon = $this->files[$data];
            } else {
                $this->imageicon = ['path' => $data];
            }
        }
        $this->dispatch('closemodal');
    }
    /* add the content for upcoming process */
    public function add($i)
    {
        $i = $i + 1;
        $this->inputi = $i;
        array_push($this->inputs, $i);
        $this->prices[$i]    = 100;
        $this->servicetypes[$i] = '';
    }
    /* save the service */
    public function save()
    {
        Gate::authorize('service_edit');
        $this->validate([
            'servicetypes.*' => 'required|exists:service_types,id',
            'prices.*'  => 'numeric|required',
            'service_name'  => 'required',
        ]);
        if (!$this->imageicon) {
            $this->addError('icon', "Please select an icon");
            return 1;
        }
        if (count($this->inputs) <= 0) {
            $this->addError('inputerror', "You must add atleast one service type");
            return 1;
        }
        $icon = $this->validatedIconValue();
        DB::transaction(function () use ($icon): void {
            $service = Service::query()->lockForUpdate()->findOrFail($this->service_id);
            $service->service_name = $this->service_name;
            $service->icon = $icon;
            $service->is_active = $this->is_active ?? 0;
            $service->save();
            ServiceDetail::where('service_id', $service->id)->delete();
            foreach ($this->inputs as $value) {
                ServiceDetail::create([
                    'service_id' => $service->id,
                    'service_type_id' => $this->servicetypes[$value],
                    'service_price' => $this->prices[$value],
                ]);
            }
            $this->service = $service;
        });
        $this->dispatch(
            'alert',
            ['type' => 'success',  'message' => 'Service has been updated!']
        );
        return redirect('/admin/service');
    }
    private function existingIconFilename($filename): string
    {
        abort_unless(is_string($filename) && basename($filename) === $filename, 422);
        abort_unless(File::exists(public_path('assets/img/service-icons/' . $filename)), 404);

        return $filename;
    }

    private function validatedIconValue(): string
    {
        $icon = $this->imageicon['path'] ?? null;
        abort_unless(is_string($icon), 422);

        if (str_contains($icon, ':')) {
            abort_unless((bool) preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*:[a-z0-9]+(?:-[a-z0-9]+)*$/', $icon), 422);

            return $icon;
        }

        return $this->existingIconFilename($icon);
    }

    /* remove the service */
    public function remove($id, $value)
    {   /* if the service input is exist */
        if (isset($this->inputs[$id])) {
            unset($this->inputs[$id]);
            unset($this->servicetypes[$value]);
            unset($this->prices[$value]);
        }
    }
}
