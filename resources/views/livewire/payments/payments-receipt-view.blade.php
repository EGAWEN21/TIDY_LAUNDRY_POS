<div class="dashboard-main-body">
    <div class="card h-100 p-0 radius-12">
        <div class="tw-py-1.5 tw-px-3 bg-base d-flex align-items-center flex-wrap gap-3 justify-content-between">
            <div class="d-flex align-items-center flex-wrap gap-3">
                <form class="navbar-search">
                    <input type="text" class="bg-base h-40-px w-auto" name="search" placeholder=" {{ $lang->data['search_here'] ?? 'Search here' }}" wire:model.live="search">
                    <iconify-icon icon="ion:search-outline" class="icon"></iconify-icon>
                </form>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive scroll-sm">
                <table class="table bordered-table sm-table mb-0">
                  <thead>
                    <tr>
                      <th scope="col">#</th>
                      <th scope="col" class=""> {{ $lang->data['date'] ?? 'Date' }}</th>
                      <th scope="col" class="">{{ $lang->data['order'] ?? 'Order' }}#</th>
                      <th scope="col" class=""> {{ $lang->data['customer'] ?? 'Customer' }}</th>
                      <th scope="col" class="">{{ $lang->data['amount'] ?? 'Amount' }}</th>
                      <th scope="col" class=""> {{ $lang->data['payment_type'] ?? 'Payment Type' }}</th>
                      <th scope="col" class=""> {{ $lang->data['note'] ?? 'Note' }}</th>  
                      <th scope="col">Status / Action</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tbody>
                        @php
                        $i = 1;
                        @endphp
                        @foreach ($payments as $row)
                        <tr>
                            <td>
                                <p class="">{{ $i++ }}</p>
                            </td>
                            <td>
                                <p class="">{{ \Carbon\Carbon::parse($row->payment_date)->format('d/m/Y') }}</p>
                            </td>
                            <td>
                                <p class="">#{{ $row->order ? $row->order->order_number : ''}}</p>
                            </td>
                            <td>
                            <p class="">{{ $row->customer ? $row->customer->name : ($lang->data['walk_in_customer'] ?? 'Walk In Customer')}}</p>
                                <p class="">{{$row->customer ? getCountryCode() : ''}} {{ $row->customer ? $row->customer->phone : '' }}</p>
                            </td>
                            <td>
                                <p class="text-primary">{{ getFormattedCurrency($row->received_amount) }}</p>
                            </td>
                            <td>
                                <span class="badge text-sm fw-semibold text-warning-600 bg-warning-100 px-20 py-9 radius-4 text-white">
                                    {{ getpaymentMode($row->payment_type) }}
                                </span>
                            </td>
                            <td>
                                <p class="">{{ $row->payment_note ? $row->payment_note : '-'}}</p>
                                @if($row->void_reason)
                                    <p class="text-danger text-xs mb-0">Reason: {{ $row->void_reason }}</p>
                                @endif
                            </td>
                            <td>
                                @if($row->reverses_payment_id)
                                    <span class="badge bg-danger-100 text-danger-600">Reversal of #{{ $row->reverses_payment_id }}</span>
                                @elseif($row->reversal)
                                    <span class="badge bg-neutral-200 text-neutral-700">Voided by #{{ $row->reversal->id }}</span>
                                @elseif(auth()->user()->hasPermission('payment_void'))
                                    <button type="button" class="btn btn-sm btn-outline-danger"
                                        wire:click="openVoid({{ $row->id }})"
                                        data-bs-toggle="modal" data-bs-target="#voidPaymentModal">
                                        Void
                                    </button>
                                @else
                                    <span class="text-secondary-light">Recorded</span>
                                @endif
                            </td>
                        </tr>
                        @endforeach
                      </tbody>
                  </tbody>
                </table>

                @if(count($payments) == 0)
                    <x-empty-item/>
                @endif

                @if($hasMorePages)
                <div x-data="{
                        init () {
                            let observer = new IntersectionObserver((entries) => {
                                entries.forEach(entry => {
                                    if (entry.isIntersecting) {
                                        @this.call('loadPayments')
                                        console.log('loading...')
                                    }
                                })
                            }, {
                                root: null
                            });
                            observer.observe(this.$el);
                        }
                    }" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-8 mt-4">
                    <div class="text-center pb-2 d-flex justify-content-center align-items-center">
                        Loading...
                        <div class="spinner-grow d-inline-flex mx-2 text-primary" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                    </div>
                </div>
                @endif
            </div>
            
        </div>
    </div>

    <div wire:ignore.self class="modal fade" id="voidPaymentModal" tabindex="-1" aria-labelledby="voidPaymentModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content radius-16 bg-base">
                <form wire:submit="voidPayment">
                    <div class="modal-header py-16 px-24 border border-top-0 border-start-0 border-end-0">
                        <h1 class="modal-title text-md" id="voidPaymentModalLabel">Void Payment</h1>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-24">
                        <p class="text-secondary-light">The original payment remains in the audit history. An equal-and-opposite reversal will be recorded.</p>
                        <label for="void_reason" class="form-label fw-semibold text-primary-light text-sm mb-8">Reason <span class="text-danger">*</span></label>
                        <textarea id="void_reason" class="form-control radius-8 @error('void_reason') is-invalid @enderror"
                            rows="4" maxlength="1000" wire:model="void_reason" required></textarea>
                        @error('void_reason')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">Record Void Reversal</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>