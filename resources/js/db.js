import Dexie from 'dexie';

export const db = new Dexie('TidyPOSDatabase');

export const getCurrentPosUserId = () => {
    const userId = globalThis?.PosConfig?.user?.id;
    return userId === undefined || userId === null ? null : String(userId);
};

export const isOwnedByCurrentPosUser = (item) => {
    const userId = getCurrentPosUserId();
    return userId !== null && String(item?.user_id ?? '') === userId;
};

export const isSyncEligible = (item, now = Date.now()) => {
    if (!['pending', 'retryable_failure'].includes(item?.status)) return false;
    return !item.next_retry_at || item.next_retry_at <= now;
};

export const classifySyncError = (error) => {
    const status = error?.response?.status;
    if (status === 401) return { category: 'authentication', status: 'auth_required' };
    if ([403, 409, 422].includes(status)) return { category: 'permanent', status: 'permanent_failure' };
    if (status === 429 || (status >= 500 && status <= 599)) {
        return { category: 'transient', status: 'retryable_failure' };
    }
    if (!status) return { category: 'transient', status: 'retryable_failure' };
    return { category: 'permanent', status: 'permanent_failure' };
};

export const getRetryDelay = (retryCount) => {
    const baseDelay = 30 * 1000;
    const maxDelay = 15 * 60 * 1000;
    return Math.min(baseDelay * (2 ** Math.max(0, retryCount - 1)), maxDelay);
};

const syncLockId = 'pos-sync';
const syncLockOwner = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
const syncLockLeaseMs = 2 * 60 * 1000;

export const acquireSyncLock = async () => {
    const now = Date.now();
    const expiresAt = now + syncLockLeaseMs;
    let acquired = false;

    await db.transaction('rw', db.syncLocks, async () => {
        const existing = await db.syncLocks.get(syncLockId);
        if (!existing || existing.expires_at <= now || existing.owner === syncLockOwner) {
            await db.syncLocks.put({ id: syncLockId, owner: syncLockOwner, expires_at: expiresAt });
            acquired = true;
        }
    });

    if (!acquired) return null;

    const renew = async () => {
        let renewed = false;
        await db.transaction('rw', db.syncLocks, async () => {
            const existing = await db.syncLocks.get(syncLockId);
            if (existing?.owner === syncLockOwner) {
                await db.syncLocks.update(syncLockId, { expires_at: Date.now() + syncLockLeaseMs });
                renewed = true;
            }
        });
        return renewed;
    };

    const release = async () => {
        await db.transaction('rw', db.syncLocks, async () => {
            const existing = await db.syncLocks.get(syncLockId);
            if (existing?.owner === syncLockOwner) {
                await db.syncLocks.delete(syncLockId);
            }
        });
    };

    release.renew = renew;
    return release;
};

export const isLegacyQueueItem = (item) => item?.user_id === null || item?.user_id === undefined;

export const adoptLegacyQueueItem = async (queueItemId, userId = getCurrentPosUserId()) => {
    if (userId === null) throw new Error('A POS user identity is required to recover legacy work.');

    let adopted = false;
    await db.transaction('rw', db.syncQueue, async () => {
        const item = await db.syncQueue.get(queueItemId);
        if (!item || !isLegacyQueueItem(item)) return;

        await db.syncQueue.update(queueItemId, {
            user_id: String(userId),
            uuid: item.uuid || item.data?.uuid || null,
            legacy_unassigned: false,
            claimed_from_legacy: true,
            claimed_at: new Date().toISOString(),
            claimed_by: String(userId),
            failure_category: item.failure_category === 'legacy_attention' ? null : item.failure_category,
            status: item.status === 'error' ? 'permanent_failure' : (item.status || 'pending'),
            next_retry_at: item.next_retry_at || 0
        });
        adopted = true;
    });

    return adopted;
};

export const saveOfflineCustomer = async (customer, userId = getCurrentPosUserId()) => {
    if (userId === null) throw new Error('A POS user identity is required to save an offline customer.');

    const ownerId = String(userId);
    await db.transaction('rw', db.userCustomers, db.syncQueue, async () => {
        await db.userCustomers.add({ ...customer, user_id: ownerId });
        await db.syncQueue.add({
            user_id: String(userId),
            uuid: customer.uuid,
            type: 'customer',
            data: customer,
            timestamp: Date.now(),
            status: 'pending',
            retry_count: 0
        });
    });
};

export const applyCustomerMapping = async ({
    localUuid,
    serverId,
    canonicalUuid,
    queueItemId,
    userId = getCurrentPosUserId()
}) => {
    if (userId === null) throw new Error('A POS user identity is required to apply a customer mapping.');

    const ownerId = String(userId);
    await db.transaction('rw', db.userCustomers, db.syncQueue, db.cart, async () => {
        const localCustomer = await db.userCustomers
            .where('[user_id+uuid]')
            .equals([ownerId, localUuid])
            .first();
        const mappedCustomer = localCustomer
            ? {
                ...localCustomer,
                id: serverId,
                uuid: canonicalUuid || localCustomer.uuid,
                user_id: ownerId,
                sync_status: 'synced'
            }
            : null;

        if (mappedCustomer) {
            if (localCustomer.id !== serverId) {
                await db.userCustomers.delete([ownerId, localCustomer.id]);
            }
            await db.userCustomers.put(mappedCustomer);
        }

        await db.syncQueue
            .filter(item => String(item.user_id ?? '') === String(userId)
                && item.type === 'order'
                && (item.data?.new_customer?.uuid === localUuid
                    || (localCustomer && item.data?.customer_id === localCustomer.id)))
            .modify(item => {
                item.data.customer_id = serverId;
                item.data.customer_name = mappedCustomer?.name ?? item.data.customer_name;
                item.data.phone_number = mappedCustomer?.phone ?? item.data.phone_number;
                item.data.new_customer = null;
            });

        if (localCustomer) {
            await db.cart
                .filter(draft => String(draft.user_id ?? draft.id ?? '') === String(userId)
                    && draft.customer_id === localCustomer.id)
                .modify({ customer_id: serverId });
        }

        if (queueItemId !== undefined && queueItemId !== null) {
            await db.syncQueue.delete(queueItemId);
        } else {
            await db.syncQueue
                .filter(item => String(item.user_id ?? '') === String(userId)
                    && item.type === 'customer'
                    && (item.uuid === localUuid || item.data?.uuid === localUuid))
                .delete();
        }
    });
};

export const queueOrderAndRetireDraft = async (orderData, userId = getCurrentPosUserId()) => {
    if (userId === null) throw new Error('A POS user identity is required to queue an order.');

    await db.transaction('rw', db.syncQueue, db.cart, async () => {
        await db.syncQueue.add({
            user_id: String(userId),
            uuid: orderData.uuid,
            type: 'order',
            data: orderData,
            timestamp: Date.now(),
            status: 'pending',
            retry_count: 0
        });
        await db.cart.delete(Number.isNaN(Number(userId)) ? userId : Number(userId));
    });
};

export const getCustomersForCurrentUser = async (userId = getCurrentPosUserId()) => {
    if (userId === null) return [];
    return db.userCustomers.where('user_id').equals(String(userId)).toArray();
};

export const replaceCustomerCatalog = async (freshCustomers, userId = getCurrentPosUserId()) => {
    if (userId === null) throw new Error('A POS user identity is required to replace the customer catalog.');

    const ownerId = String(userId);
    await db.transaction('rw', db.userCustomers, async () => {
        const ownedCustomers = await db.userCustomers.where('user_id').equals(ownerId).toArray();
        const pendingCustomers = ownedCustomers.filter(customer => customer.sync_status === 'pending');

        await db.userCustomers.where('user_id').equals(ownerId).delete();
        if (freshCustomers.length > 0) {
            await db.userCustomers.bulkPut(freshCustomers.map(customer => ({ ...customer, user_id: ownerId })));
        }
        if (pendingCustomers.length > 0) await db.userCustomers.bulkPut(pendingCustomers);
    });
};

db.version(1).stores({
    services: 'id, service_name, is_active',
    serviceTypes: 'id, service_type_name, position',
    serviceDetails: 'id, service_id, service_type_id, service_price',
    addons: 'id, addon_name, addon_price',
    customers: 'id, uuid, phone, name, email, tax_number, address, sync_status', // sync_status: 'synced', 'pending'
    settings: 'id, tax_percentage, tax_type, financial_year_id, currency',
    cart: 'id, uuid, items, addons, customer_id, total, tax, discount, payments, status',
    syncQueue: '++id, type, data, timestamp' // type: 'order' or 'customer'
});

db.version(2).stores({
    services: 'id, service_name, is_active',
    serviceTypes: 'id, service_type_name, position',
    serviceDetails: 'id, service_id, service_type_id, service_price',
    addons: 'id, addon_name, addon_price',
    customers: 'id, uuid, phone, name, email, tax_number, address, sync_status',
    settings: 'id, tax_percentage, tax_type, financial_year_id, currency',
    cart: 'id, uuid, items, addons, customer_id, total, tax, discount, payments, status',
    syncQueue: '++id, type, data, timestamp, status, retry_count'
}).upgrade(tx => {
    return tx.syncQueue.toCollection().modify(queueItem => {
        queueItem.status = 'pending';
        queueItem.retry_count = 0;
    });
});

db.version(3).stores({
    services: 'id, service_name, is_active',
    serviceTypes: 'id, service_type_name, position',
    serviceDetails: 'id, service_id, service_type_id, service_price',
    addons: 'id, addon_name, addon_price',
    customers: 'id, uuid, phone, name, email, tax_number, address, sync_status',
    settings: 'id, tax_percentage, tax_type, financial_year_id, currency',
    cart: 'id, uuid, items, addons, customer_id, total, tax, discount, payments, status',
    syncQueue: '++id, type, data, timestamp, status, retry_count, error_message'
}).upgrade(tx => {
    return tx.syncQueue.toCollection().modify(queueItem => {
        queueItem.error_message = '';
    });
});

db.version(4).stores({
    services: 'id, service_name, is_active',
    serviceTypes: 'id, service_type_name, position',
    serviceDetails: 'id, service_id, service_type_id, service_price',
    addons: 'id, addon_name, addon_price',
    customers: 'id, uuid, phone, name, email, tax_number, address, sync_status',
    settings: 'id, tax_percentage, tax_type, financial_year_id, currency',
    cart: 'id, uuid, user_id, items, addons, customer_id, total, tax, discount, payments, status, notes',

    syncQueue: '++id, type, uuid, user_id, data, timestamp, status, retry_count, error_message'
});

db.version(5).stores({
    services: 'id, service_name, is_active',
    serviceTypes: 'id, service_type_name, position',
    serviceDetails: 'id, service_id, service_type_id, service_price',
    addons: 'id, addon_name, addon_price',
    customers: 'id, uuid, phone, name, email, tax_number, address, sync_status',
    settings: 'id, tax_percentage, tax_type, financial_year_id, currency',
    cart: 'id, uuid, user_id, items, addons, customer_id, total, tax, discount, payments, status, notes',
    syncQueue: '++id, type, uuid, user_id, data, timestamp, status, retry_count, error_message'
}).upgrade(tx => {
    return tx.syncQueue.toCollection().modify(queueItem => {
        // Pre-ownership records require explicit adoption because their payload has no creator identifier.
        queueItem.uuid = queueItem.uuid || queueItem.data?.uuid || null;
        queueItem.user_id = null;
        queueItem.legacy_unassigned = true;
    });
});

db.version(6).stores({
    services: 'id, service_name, is_active',
    serviceTypes: 'id, service_type_name, position',
    serviceDetails: 'id, service_id, service_type_id, service_price',
    addons: 'id, addon_name, addon_price',
    customers: 'id, uuid, phone, name, email, tax_number, address, sync_status',
    settings: 'id, tax_percentage, tax_type, financial_year_id, currency',
    cart: 'id, uuid, user_id, items, addons, customer_id, total, tax, discount, payments, status, notes',
    syncQueue: '++id, type, uuid, user_id, data, timestamp, status, retry_count, error_message, failure_category, next_retry_at, last_attempt_at'
}).upgrade(tx => {
    return tx.syncQueue.toCollection().modify(queueItem => {
        queueItem.failure_category = queueItem.failure_category || (queueItem.status === 'error' ? 'legacy_attention' : null);
        queueItem.status = queueItem.status === 'error' ? 'permanent_failure' : (queueItem.status || 'pending');
        queueItem.next_retry_at = queueItem.next_retry_at || 0;
        queueItem.last_attempt_at = queueItem.last_attempt_at || null;
    });
});

db.version(7).stores({
    services: 'id, service_name, is_active',
    serviceTypes: 'id, service_type_name, position',
    serviceDetails: 'id, service_id, service_type_id, service_price',
    addons: 'id, addon_name, addon_price',
    customers: 'id, uuid, phone, name, email, tax_number, address, sync_status',
    settings: 'id, tax_percentage, tax_type, financial_year_id, currency',
    cart: 'id, uuid, user_id, items, addons, customer_id, total, tax, discount, payments, status, notes',
    syncQueue: '++id, type, uuid, user_id, data, timestamp, status, retry_count, error_message, failure_category, next_retry_at, last_attempt_at',
    syncLocks: 'id, owner, expires_at'
});

db.version(8).stores({
    services: 'id, service_name, is_active',
    serviceTypes: 'id, service_type_name, position',
    serviceDetails: 'id, service_id, service_type_id, service_price',
    addons: 'id, addon_name, addon_price',
    customers: 'id, uuid, phone, name, email, tax_number, address, sync_status',
    userCustomers: '[user_id+id], user_id, [user_id+uuid], phone, name, email, tax_number, address, sync_status',
    settings: 'id, tax_percentage, tax_type, financial_year_id, currency',
    cart: 'id, uuid, user_id, items, addons, customer_id, total, tax, discount, payments, status, notes',
    syncQueue: '++id, type, uuid, user_id, data, timestamp, status, retry_count, error_message, failure_category, next_retry_at, last_attempt_at',
    syncLocks: 'id, owner, expires_at'
}).upgrade(async tx => {
    const legacyCustomers = await tx.table('customers').toArray();
    const customerQueueItems = await tx.table('syncQueue')
        .filter(item => item.type === 'customer' && !isLegacyQueueItem(item))
        .toArray();

    for (const queueItem of customerQueueItems) {
        const uuid = queueItem.uuid || queueItem.data?.uuid;
        const legacyCustomer = legacyCustomers.find(customer => customer.uuid === uuid);
        const customer = legacyCustomer || queueItem.data;
        if (!customer?.id || !uuid) continue;

        await tx.table('userCustomers').put({
            ...customer,
            uuid,
            user_id: String(queueItem.user_id),
            sync_status: 'pending'
        });
    }

    // Legacy catalog rows had no owner and must not be assigned to the next cashier.
    await tx.table('customers').clear();
});
