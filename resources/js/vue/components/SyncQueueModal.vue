<template>
    <div ref="modalElement" class="modal fade" id="syncQueueModal" tabindex="-1" role="dialog" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
            <div class="modal-content radius-16 bg-base">
                <div class="modal-header py-16 px-24 border border-top-0 border-start-0 border-end-0">
                    <div class="d-flex align-items-center gap-3">
                        <div class="icon-circle-sm bg-primary-50 text-primary-600">
                            <iconify-icon icon="mdi:cloud-sync-outline" class="fs-4"></iconify-icon>
                        </div>
                        <h1 class="modal-title text-md m-0">Sync Manager Dashboard</h1>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                
                <div class="modal-body p-24">
                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <p class="text-secondary-light m-0 text-sm">Manage pending offline orders and customers securely.</p>
                        <button @click="forceSync" class="btn btn-primary btn-sm d-flex align-items-center gap-2" :disabled="pos.isSyncing">
                            <iconify-icon icon="mdi:refresh" :class="{'tw-animate-spin': pos.isSyncing}"></iconify-icon>
                            {{ pos.isSyncing ? 'Syncing...' : 'Sync Now' }}
                        </button>
                    </div>

                    <div v-if="isLoading" class="text-center py-5">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                    </div>
                    
                    <div v-else-if="queueItems.length === 0 && legacyItems.length === 0" class="text-center py-5 empty-state">
                        <iconify-icon icon="mdi:cloud-check" class="display-1 text-success opacity-50 mb-3"></iconify-icon>
                        <h5 class="fw-semibold">All Caught Up!</h5>
                        <p class="text-secondary-light text-sm">There are no pending items in the offline queue.</p>
                    </div>

                    <div v-else class="table-responsive">
                        <div v-if="legacyItems.length > 0" class="alert alert-info mb-3" role="status">
                            <div class="fw-semibold">Legacy offline work found on this device</div>
                            <div class="text-sm">
                                These items were saved by an older TidyPOS version that did not record the cashier.
                                Review each item and recover only work that belongs to your account.
                            </div>
                        </div>
                        <div v-if="attentionCount > 0" class="alert alert-warning mb-3" role="status">
                            {{ attentionCount }} item(s) need attention and were not retried automatically.
                        </div>
                        <table class="table basic-border-table mb-0 tw-text-sm">
                            <thead>
                                <tr>
                                    <th>Type</th>
                                    <th>Details</th>
                                    <th>Status</th>
                                    <th>Time</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in displayedItems" :key="item.id" class="align-middle">
                                    <td>
                                        <span :class="['badge radius-8 px-12 py-4', item.type === 'order' ? 'bg-primary-50 text-primary-600' : 'bg-info-50 text-info-600']">
                                            {{ item.type.toUpperCase() }}
                                        </span>
                                    </td>
                                    <td>
                                        <div class="fw-medium text-dark">{{ getDetails(item) }}</div>
                                        <div class="text-xs text-secondary-light">Retries: {{ item.retry_count || 0 }}</div>
                                        <div v-if="item.failure_category" class="text-xs text-secondary-light">Category: {{ formatCategory(item.failure_category) }}</div>
                                        <div v-if="item.claimed_from_legacy" class="text-xs text-info-600">Recovered from an older TidyPOS queue</div>
                                        <div v-if="isLegacyQueueItem(item)" class="text-xs text-info-600">Owner was not recorded by the older app version</div>
                                    </td>
                                    <td>
                                        <span v-if="isLegacyQueueItem(item)" class="badge bg-info-50 text-info-600 radius-8 px-12 py-4">Recovery needed</span>
                                        <span v-else-if="item.status === 'pending'" class="badge bg-warning-50 text-warning-600 radius-8 px-12 py-4">Pending</span>
                                        <span v-else-if="item.status === 'permanent_failure'" class="badge bg-danger-50 text-danger-600 radius-8 px-12 py-4">Needs attention</span>
                                        <span v-else-if="item.status === 'retryable_failure'" class="badge bg-warning-50 text-warning-600 radius-8 px-12 py-4">Retry scheduled</span>
                                        <span v-else-if="item.status === 'pending_approval'" class="badge bg-info-50 text-info-600 radius-8 px-12 py-4">Awaiting approval</span>
                                        <span v-else class="badge bg-secondary-100 text-secondary-600 radius-8 px-12 py-4">{{ item.status || 'Unknown' }}</span>
                                        <div v-if="item.status === 'pending_approval'" class="tw-text-xs tw-text-blue-600 tw-mt-1">Awaiting manager approval</div>
                                        <div v-if="item.next_retry_at && item.status === 'retryable_failure'" class="tw-text-xs tw-text-orange-600 tw-mt-1">Next retry: {{ formatDateTime(item.next_retry_at) }}</div>
                                        <div v-if="item.last_attempt_at" class="tw-text-xs tw-text-secondary-light tw-mt-1">Last attempt: {{ formatDateTime(item.last_attempt_at) }}</div>
                                        <div v-if="item.error_message" class="tw-text-xs tw-text-red-500 tw-mt-1 tw-max-w-[200px]">
                                            {{ item.error_message }}
                                        </div>
                                    </td>
                                    <td class="text-secondary-light text-xs">
                                        {{ formatTime(item.timestamp) }}
                                    </td>
                                    <td class="text-end">
                                        <div class="d-flex justify-content-end gap-2">
                                            <button v-if="isLegacyQueueItem(item)" @click="recoverLegacyItem(item)" class="btn btn-sm btn-outline-info radius-8 d-inline-flex align-items-center justify-content-center p-2 tw-gap-1" title="Recover this legacy item">
                                                <iconify-icon icon="mdi:account-check-outline"></iconify-icon> Recover
                                            </button>
                                            <button v-if="!isLegacyQueueItem(item) && item.type === 'order' && item.status === 'permanent_failure'" @click="editAndFix(item)" class="btn btn-sm btn-outline-primary radius-8 d-inline-flex align-items-center justify-content-center p-2 tw-gap-1" title="Edit & Fix Order">
                                                <iconify-icon icon="mdi:pencil-outline"></iconify-icon> Fix
                                            </button>
                                            <button v-if="item.status === 'retryable_failure'" @click="retryItem(item)" class="btn btn-sm btn-outline-warning radius-8 d-inline-flex align-items-center justify-content-center p-2" title="Retry Sync">
                                                <iconify-icon icon="mdi:refresh"></iconify-icon>
                                            </button>
                                            <button v-if="!isLegacyQueueItem(item)" @click="deleteItem(item.id)" class="btn btn-sm btn-outline-danger radius-8 d-inline-flex align-items-center justify-content-center p-2" title="Delete Offline Data">
                                                <iconify-icon icon="mdi:trash-can-outline"></iconify-icon>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>

<script setup>
import { computed, ref, onMounted, onUnmounted } from 'vue';
import { usePosStore } from '../../stores/posStore';
import { adoptLegacyQueueItem, db, getCurrentPosUserId, isLegacyQueueItem, isOwnedByCurrentPosUser } from '../../db';
import { toast } from 'vue3-toastify';
import axios from 'axios';

const pos = usePosStore();
const modalElement = ref(null);
const queueItems = ref([]);
const legacyItems = ref([]);
const isLoading = ref(true);
const attentionCount = ref(0);
const displayedItems = computed(() => [...legacyItems.value, ...queueItems.value]);

const fetchQueue = async () => {
    isLoading.value = true;
    try {
        if (pos.isOnline) {
            try {
                const response = await axios.get('/api/pos/rejected-orders');
                const rejected = (response.data?.data ?? response.data)?.rejected_orders || [];
                
                const userId = getCurrentPosUserId();
                if (userId !== null) {
                    const ownedQueue = (await db.syncQueue.toArray()).filter(isOwnedByCurrentPosUser);
                    for (const req of rejected) {
                        const existing = ownedQueue.find(q => q.uuid === req.uuid || (q.data && q.data.uuid === req.uuid));
                        if (!existing) {
                            const queueId = await db.syncQueue.add({
                                user_id: userId,
                                uuid: req.uuid,
                                type: 'order',
                                status: 'permanent_failure',
                                failure_category: 'rejected',
                                error_message: `Manager Rejected: ${req.rejection_reason || 'No reason provided'}`,
                                retry_count: 0,
                                timestamp: new Date(req.updated_at).getTime(),
                                data: req.payload
                            });
                            ownedQueue.push({ id: queueId, user_id: userId, uuid: req.uuid, data: req.payload });
                        }
                    }
                }
            } catch (err) {
                console.error("Could not fetch rejected orders:", err);
            }
        }
        
        const allItems = await db.syncQueue.orderBy('timestamp').reverse().toArray();
        queueItems.value = allItems.filter(isOwnedByCurrentPosUser);
        legacyItems.value = allItems.filter(isLegacyQueueItem);
        attentionCount.value = queueItems.value.filter(item => item.status === 'permanent_failure').length;
    } catch (e) {
        console.error(e);
        toast.error("Failed to load sync queue.");
    } finally {
        isLoading.value = false;
    }
};

const recoverLegacyItem = async (item) => {
    const userName = window.PosConfig?.user?.name || 'the signed-in cashier';
    const confirmed = confirm(
        `Recover this ${item.type} as work belonging to ${userName}? `
        + 'After recovery it will enter this account\'s normal synchronization queue.'
    );
    if (!confirmed) return;

    try {
        const adopted = await adoptLegacyQueueItem(item.id);
        if (!adopted) {
            toast.warning('This legacy item was already recovered or is no longer available.');
        } else {
            toast.success('Legacy offline work recovered. Review it, then synchronize when ready.');
        }
        await fetchQueue();
    } catch (error) {
        console.error('Could not recover legacy queue item:', error);
        toast.error('Legacy offline work could not be recovered. It remains stored on this device.');
    }
};

const forceSync = async () => {
    if (!pos.isOnline) {
        toast.warning("You are currently offline. Cannot sync.");
        return;
    }
    const result = await pos.syncOfflineData();
    if (result.success) {
        toast.success(result.requiresApproval && Object.keys(result.requiresApproval).length
            ? 'Orders submitted for manager approval.'
            : 'Sync completed successfully.');
    } else if (result.outcome === 'nothing_to_sync') {
        toast.info('There are no pending items to synchronize.');
    } else if (result.outcome === 'attention_required') {
        toast.warning('No pending items were synchronized. Review the items needing attention.');
    } else if (result.reason === 'reauth_required') {
        toast.warning('Authentication is required before synchronization can continue.');
    } else {
        toast.error('Synchronization failed for some items. Review the details below.');
    }
    await fetchQueue();
};

const retryItem = async (item) => {
    if (!isOwnedByCurrentPosUser(item) || item.status !== 'retryable_failure') return;
    await db.syncQueue.update(item.id, {
        status: 'pending',
        next_retry_at: 0,
        error_message: '',
        failure_category: null
    });
    toast.info('Item scheduled for retry.');
    await fetchQueue();
};

const deleteItem = async (id) => {
    if (confirm("Are you sure you want to delete this offline item? This cannot be undone.")) {
        const item = await db.syncQueue.get(id);
        if (!item || !isOwnedByCurrentPosUser(item)) {
            toast.error('This queue item is not available to the current user.');
            return;
        }
        await db.syncQueue.delete(id);
        toast.success("Item deleted from queue.");
        await fetchQueue();
    }
};

const getDetails = (item) => {
    if (item.type === 'order') {
        return `${item.data.customer_name || 'Walk-in Customer'} - ${pos.settings.currency || '$'}${item.data.total}`;
    }
    if (item.type === 'customer') {
        return `${item.data.name} (${item.data.phone})`;
    }
    return 'Unknown Data';
};

const formatTime = (ts) => {
    return new Date(ts).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', month: 'short', day: 'numeric' });
};

const formatDateTime = (ts) => {
    if (!ts) return '—';
    return new Date(ts).toLocaleString([], {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit'
    });
};

const formatCategory = (category) => {
    return String(category)
        .replaceAll('_', ' ')
        .replace(/\b\w/g, character => character.toUpperCase());
};

const editAndFix = async (item) => {
    pos.cart = item.data.details.map(d => ({
        service_id: d.service_id,
        service_type_name: d.service_name,
        service_type_ids: d.service_type_ids || [],
        quantity: d.service_quantity,
        price: d.service_price,
        color_code: d.color_code || ''
    }));
    
    pos.cartUuid = item.uuid || (item.data && item.data.uuid) || null;
    pos.cartCustomer = item.data.new_customer || pos.customers.find(c => c.id === item.data.customer_id) || null;
    pos.payments = item.data.payments || [];
    pos.orderDate = item.data.order_date;
    pos.deliveryDate = item.data.delivery_date;
    pos.discount = item.data.discount;
    
    // Delete the failed order from queue since we're fixing it
    if (!isOwnedByCurrentPosUser(item)) {
        toast.error('This queue item is not available to the current user.');
        return;
    }
    await db.syncQueue.delete(item.id);
    
    toast.info("Order loaded for fixing.");
    
    // Close modal
    const modalEl = document.getElementById('syncQueueModal');
    if (typeof window.bootstrap !== 'undefined') {
        const mInst = window.bootstrap.Modal.getOrCreateInstance(modalEl);
        if (mInst) mInst.hide();
    } else if (typeof window.$ !== 'undefined') {
        window.$('#syncQueueModal').modal('hide');
    }
};

onMounted(() => {
    modalElement.value?.addEventListener('show.bs.modal', fetchQueue);
    fetchQueue();
});

onUnmounted(() => {
    modalElement.value?.removeEventListener('show.bs.modal', fetchQueue);
});
</script>

<style scoped>
.icon-circle-sm {
    width: 40px;
    height: 40px;
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
}
.empty-state {
    background: #f8fafc;
    border-radius: 16px;
    border: 1px dashed #cbd5e1;
}
</style>
