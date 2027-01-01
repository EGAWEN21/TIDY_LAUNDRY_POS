<?php

namespace App\Livewire\Settings;

use Livewire\Component;
use App\Models\Translation;
use App\Models\MasterSettings;
use Livewire\Attributes\Title;

class SmsSettings extends Component
{
    public $accountsid;

    public $auth_token;

    public $twilio_number;

    public $store;

    public $enabled;

    public $format;

    public $replacer;

    public $replacement;

    public $create_order;

    public $status_change;

    public $delivered_only;

    public $ready_to_deliver_only;

    public $lang;
    public $global_daily_limit = 100;
    #[Title('SMS Settings')]
    public function render()
    {
        return view('livewire.settings.sms-settings');
    }
    public function mount()
    {
        if (!\Illuminate\Support\Facades\Gate::allows('setting_sms')) {
            abort(404);
        }
        $settings = new MasterSettings();
        $site = $settings->siteData();
        $this->replacer = [
            '<name>' => 'Name',
            '<order_date>' => 'Order Date',
            '<delivery_date>' => 'Delivery Date',
            '<no_of_products>' => 'No Of Products',
            '<total>' => 'Total',
            '<discount>' => 'Discount',
            '<paid>' => 'Paid Amount',
            '<status>'  => 'Status',
            '<order_number>'    => 'Order Number',
            '<current_time>'    => 'Current Time'
        ];
        $this->accountsid = (isset($site['sms_account_sid']) && !empty($site['sms_account_sid'])) ? $site['sms_account_sid'] : '';
        $this->auth_token = (isset($site['sms_auth_token']) && !empty($site['sms_auth_token'])) ? $site['sms_auth_token'] : '';
        $this->twilio_number = (isset($site['sms_twilio_number']) && !empty($site['sms_twilio_number'])) ? $site['sms_twilio_number'] : '';
        $this->enabled = (isset($site['sms_enabled']) && !empty($site['sms_enabled'])) ? $site['sms_enabled'] : 0;
        $this->create_order = (isset($site['sms_createorder']) && !empty($site['sms_createorder'])) ? $site['sms_createorder'] : 'Hi <name> An Order #<order_number> was created and will be delivered on <delivery_date> Your Order Total is <total>.';
        $this->status_change = (isset($site['sms_statuschange']) && !empty($site['sms_statuschange'])) ? $site['sms_statuschange'] : 'Hi <name> Your Order #<order_number> status has been changed to <status> on <current_time>';
        $this->delivered_only = (isset($site['sms_delivered_only']) && !empty($site['sms_delivered_only'])) ? $site['sms_delivered_only'] : 0;
        $this->ready_to_deliver_only = (isset($site['sms_ready_to_deliver_only']) && !empty($site['sms_ready_to_deliver_only'])) ? $site['sms_ready_to_deliver_only'] : 0;
        $this->global_daily_limit = (isset($site['sms_global_daily_limit']) && !empty($site['sms_global_daily_limit'])) ? $site['sms_global_daily_limit'] : 100;
        $this->enabled = $this->enabled == 1 ? true : false;
        if (session()->has('selected_language')) {   /*if session has selected language */
            $this->lang = Translation::where('id', session()->get('selected_language'))->first();
        } else {
            /* if session has no selected language */
            $this->lang = Translation::where('default', 1)->first();
        }
    }
    public function save()
    {
        \Illuminate\Support\Facades\Gate::authorize('setting_sms');
        if ($this->enabled) {
            $this->validate([
                'accountsid'    => 'required',
                'auth_token'    => 'required',
                'twilio_number' => 'required'
            ]);
        }
        $settings = new MasterSettings();
        $site = $settings->siteData();
        $site['sms_account_sid'] = $this->accountsid;
        $site['sms_auth_token'] = $this->auth_token;
        $site['sms_twilio_number'] = $this->twilio_number;
        $site['sms_enabled'] = $this->enabled ? 1 : 0;
        $site['sms_createorder'] = $this->create_order;
        $site['sms_statuschange'] = $this->status_change;
        $site['sms_delivered_only'] = $this->delivered_only;
        $site['sms_ready_to_deliver_only'] = $this->ready_to_deliver_only;
        if ($this->global_daily_limit < 100) {
            $this->global_daily_limit = 100;
        }
        $site['sms_global_daily_limit'] = $this->global_daily_limit;
        foreach ($site as $key => $value) {
            MasterSettings::updateOrCreate(['master_title' => $key], ['master_value' => $value]);
        }
        $this->dispatch(
            'alert',
            ['type' => 'success',  'message' => 'Settings Updated!']
        );
    }
    public function addTextToItem($replace, $index)
    {
        if ($index == 1) {
            $this->create_order = $this->create_order.$replace;
        } else {

            $this->status_change = $this->status_change.$replace;
        }
    }
}
