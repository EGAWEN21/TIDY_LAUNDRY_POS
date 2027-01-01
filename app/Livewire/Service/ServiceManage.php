<?php

namespace App\Livewire\Service;

use Livewire\Component;
use App\Models\Service;
use App\Models\ServiceDetail;
use File;
use App\Models\ServiceType;
use App\Models\Translation;
use Illuminate\Support\Facades\Gate;
use Livewire\WithFileUploads;
use Livewire\Attributes\Title;

class ServiceManage extends Component
{
    use WithFileUploads;

    public $newIcon;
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
    public $lang;
    /* render the page */
    #[Title('Manage Service')]
    public function render()
    {
        return view('livewire.service.service-manage');
    }
    /* process before mount */
    public function mount()
    {
        if (!\Illuminate\Support\Facades\Gate::allows('service_create')) {
            abort(404);
        }
        $this->service_types = ServiceType::latest()->get();
        $this->loadIcons();
        if (session()->has('selected_language')) { /* if session has selected language */
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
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
        Gate::authorize('service_create');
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
        Gate::authorize('service_create');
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

    /* select Icon */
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
        Gate::authorize('service_create');
        $this->validate([
            'servicetypes.*' => 'required|exists:service_types,id',
            'prices.*'  => 'numeric|required',
            'service_name'  => 'required',
        ]);
        /* if image icon is not selected send error alert*/
        if (!$this->imageicon) {
            $this->addError('icon', "Please select an icon");
            return 1;
        }
        /* if service is not selected */
        if (count($this->inputs) <= 0) {
            $this->addError('inputerror', "You must add atleast one service type");
            return 1;
        }
        $icon = $this->validatedIconValue();
        $service = Service::create([
            'service_name'  => $this->service_name,
            'icon'  => $icon,
            'is_active' => $this->is_active
        ]);
        foreach ($this->inputs as $key => $value) {
            $servicetype = ServiceType::where('id', $this->servicetypes[$value])->first();
            if ($servicetype) {
                ServiceDetail::create([
                    'service_id' => $service->id,
                    'service_type_id'    => $servicetype->id,
                    'service_price'  => $this->prices[$value],
                ]);
            }
        }
        $this->dispatch(
            'alert',
            ['type' => 'success',  'message' => 'Service has been created!']
        );
        return redirect()->route('service');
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
    {
        if (isset($this->inputs[$id])) {
            unset($this->inputs[$id]);
            unset($this->servicetypes[$value]);
            unset($this->prices[$value]);
        }
    }
}
