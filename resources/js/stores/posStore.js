import { defineStore } from 'pinia';

import {
    db,
    getCustomersForCurrentUser,
    getCurrentPosUserId,
    isOwnedByCurrentPosUser,
    isSyncEligible,
    replaceCustomerCatalog
} from '../db';
import axios from 'axios';
import { useSyncEngine } from '../composables/useSyncEngine';

const unwrapApiData = (response) => response?.data?.data ?? response?.data ?? {};
const draftPersistenceByStore = new WeakMap();

const today = () => new Date().toISOString().split('T')[0];
const defaultDeliveryDate = () => {
    const date = new Date();
    date.setDate(date.getDate() + 2);
    return date.toISOString().split('T')[0];
};

const hasMeaningfulDraft = (state) => state.cart.length > 0
    || state.cartAddons.length > 0
    || Boolean(state.cartCustomer)
    || state.payments.length > 0
    || Boolean(String(state.paymentNotes || '').trim())
    || Number(state.discount || 0) !== 0
    || Boolean(state.cartUuid)
    || state.orderDate !== today()
    || state.deliveryDate !== defaultDeliveryDate();

export const usePosStore = defineStore('pos', {
    state: () => ({
        services: [],
        serviceTypes: [],
        serviceDetails: [],
        addons: [],
        customers: [],
        settings: { tax_percentage: 0, tax_type: 1, currency: '$' },
        cart: [],
        cartUuid: null,
        cartAddons: [],
        cartCustomer: null,
        payments: [],
        cartDiscountType: null,
        paymentNotes: '',
        discount: 0,
        orderDate: today(),
        deliveryDate: defaultDeliveryDate(),
        customerQuery: '',
        isOnline: navigator.onLine,
        isSyncing: false,
        isSubmittingOrder: false,
        lastSyncTimestamp: 0,
        needsReAuth: false,
        syncErrors: 0,
        backgroundUpdateTimer: null,
        unsubscribeFromPersistence: null,
        isInitialized: false,
    }),
    
    getters: {
        cartOrderId: (state) => {
            return `OFFLINE-${Date.now().toString().slice(-6)}`;
        },
        currentBalance: (state) => {
            const total = state.cart.reduce((t, i) => t + (i.price * i.quantity), 0) + 
                          state.cartAddons.reduce((t, a) => t + a.price, 0);
            const paid = state.payments.reduce((t, p) => t + p.amount, 0);
            return total - paid;
        },
        cartSubTotal: (state) => {
            return state.cart.reduce((total, item) => total + (item.price * item.quantity), 0);
        },
        cartTotalItems: (state) => {
            return state.cart.reduce((total, item) => total + item.quantity, 0);
        },
        cartAddonsTotal: (state) => {
            return state.cartAddons.reduce((total, addon) => total + addon.price, 0);
        },
        cartTax: (state) => {
            // Simplified tax logic, should match PosScreen.php exactly
            let total = 0;
            const sub = state.cartSubTotal + state.cartAddonsTotal;
            if(state.settings.tax_type == 2) {
                // Tax included in price
                const taxFree = sub * (100 / (100 + parseFloat(state.settings.tax_percentage)));
                total = sub - taxFree;
            } else {
                // Tax excluded
                total = sub * (parseFloat(state.settings.tax_percentage) / 100);
            }
            return total;
        },
        cartDiscount: (state) => {
            return parseFloat(state.discount) || 0;
        },
        cartTotal: (state) => {
            let total = 0;
            if(state.settings.tax_type == 2) {
                total = state.cartSubTotal + state.cartAddonsTotal;
            } else {
                total = state.cartSubTotal + state.cartAddonsTotal + state.cartTax;
            }
            return Math.max(0, total - (parseFloat(state.discount) || 0));
        },
        calculateItemTax: (state) => {
            return (item) => {
                let tax = 0;
                if(state.settings.tax_type == 2) {
                    const taxFree = item.price * (100 / (100 + parseFloat(state.settings.tax_percentage)));
                    tax = (item.price - taxFree) * item.quantity;
                } else {
                    tax = (item.price * (parseFloat(state.settings.tax_percentage) / 100)) * item.quantity;
                }
                return tax;
            }
        },
        calculateItemTotal: (state) => {
            return (item) => {
                if(state.settings.tax_type == 2) {
                    return item.price * item.quantity;
                }
                const tax = (item.price * (parseFloat(state.settings.tax_percentage) / 100)) * item.quantity;
                return (item.price * item.quantity) + tax;
            }
        }
    },

    actions: {
        async initialize() {
            if (this.isInitialized) return;
            this.isInitialized = true;

            // Request persistent storage to prevent silent eviction
            if (navigator.storage && navigator.storage.persist) {
                navigator.storage.persist().then(granted => {
                    if (granted) console.log("Storage will not be cleared except by explicit user action");
                });
            }

            window.addEventListener('online', this.updateOnlineStatus);
            window.addEventListener('offline', this.updateOnlineStatus);
            
            axios.defaults.headers.common['Accept'] = 'application/json';
            axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
            if (window.PosConfig.apiToken) {
                axios.defaults.headers.common['Authorization'] = `Bearer ${window.PosConfig.apiToken}`;
            } else {
                delete axios.defaults.headers.common['Authorization'];
            }

            // ALWAYS load from local immediately so the UI is instantly usable
            await this.loadFromLocal();

            if(this.isOnline) {
                // Fire and forget background sync to prevent blocking the UI on slow/dead networks
                this.syncOfflineData().then(() => {
                    return this.fetchFromServer();
                }).catch(err => {
                    console.warn("Background boot sync failed:", err);
                });
            }

            // Background Auto-Updater Engine
            this.backgroundUpdateTimer = window.setInterval(async () => {
                if(this.isOnline && !this.isSyncing) {
                    // Pause background polling if cart is active or if there are items in the queue
                    const actionableQueueCount = await db.syncQueue
                        .filter(item => isOwnedByCurrentPosUser(item) && isSyncEligible(item))
                        .count();
                    if (this.cart.length > 0) {
                        return; // Do not sync or refresh catalog while active cart work is present
                    }
                    if (actionableQueueCount > 0) {
                        await this.syncOfflineData();
                        return; // Process due queue work before refreshing the catalog
                    }

                    try {
                        const res = await axios.get('/api/pos/check-update');
                        if(unwrapApiData(res).timestamp > this.lastSyncTimestamp) {
                            console.log('Background Sync: Updates detected. Silently updating local database...');
                            await this.fetchFromServer();
                        }
                    } catch (e) {
                        // ignore background errors
                    }
                }
            }, 60000); // 60 seconds

            // Serialize draft writes so checkout can wait for all earlier persistence before
            // atomically enqueueing the order and retiring the draft.
            this.unsubscribeFromPersistence = this.$subscribe((mutation, state) => {
                if (!window.PosConfig || !window.PosConfig.user || state.isSubmittingOrder) return;

                const userId = window.PosConfig.user.id;
                const draft = hasMeaningfulDraft(state)
                    ? {
                        id: userId,
                        uuid: 'OFFLINE-CART',
                        cart_uuid: state.cartUuid,
                        user_id: userId,
                        items: JSON.parse(JSON.stringify(state.cart)),
                        addons: JSON.parse(JSON.stringify(state.cartAddons)),
                        customer_id: state.cartCustomer ? state.cartCustomer.id : null,
                        total: state.cartTotal,
                        tax: state.cartTax,
                        discount: state.discount,
                        discount_type: state.cartDiscountType,
                        payments: JSON.parse(JSON.stringify(state.payments)),
                        status: 'draft',
                        notes: state.paymentNotes,
                        order_date: state.orderDate,
                        delivery_date: state.deliveryDate
                    }
                    : null;
                const previousWrite = draftPersistenceByStore.get(this) || Promise.resolve();
                const nextWrite = previousWrite
                    .catch(() => {})
                    .then(() => draft ? db.cart.put(draft) : db.cart.delete(userId));

                draftPersistenceByStore.set(this, nextWrite);
                nextWrite.catch(err => console.error('Failed to save draft to IndexedDB:', err));
            });
        },

        dispose() {
            window.removeEventListener('online', this.updateOnlineStatus);
            window.removeEventListener('offline', this.updateOnlineStatus);
            if (this.backgroundUpdateTimer) window.clearInterval(this.backgroundUpdateTimer);
            if (this.unsubscribeFromPersistence) this.unsubscribeFromPersistence();
            this.backgroundUpdateTimer = null;
            this.unsubscribeFromPersistence = null;
            this.isInitialized = false;
        },

        updateOnlineStatus() {
            this.isOnline = navigator.onLine;
            if(this.isOnline) {
                this.syncOfflineData();
                // Also trigger an immediate check for updates when coming online
                axios.get('/api/pos/check-update').then(async res => {
                    if(unwrapApiData(res).timestamp > this.lastSyncTimestamp) {
                        const actionableQueueCount = await db.syncQueue
                                                .filter(item => isOwnedByCurrentPosUser(item) && isSyncEligible(item))
                                                .count();
                        if (this.cart.length === 0 && actionableQueueCount === 0) {
                            this.fetchFromServer();
                        }
                    }
                }).catch(() => {});
            }
        },

        async fetchFromServer() {
            try {
                const response = await axios.get('/api/pos/init');
                const data = response.data.data ?? response.data;
                this.lastSyncTimestamp = data.timestamp || 0;
                
                // Clear old data and save new
                await db.transaction('rw', db.services, db.serviceTypes, db.serviceDetails, db.addons, db.settings, async () => {
                    await db.services.clear();
                    await db.serviceTypes.clear();
                    await db.serviceDetails.clear();
                    await db.addons.clear();
                    await db.settings.clear();

                    await db.services.bulkAdd(data.services);
                    await db.serviceTypes.bulkAdd(data.service_types);
                    await db.serviceDetails.bulkAdd(data.service_details);
                    await db.addons.bulkAdd(data.addons);
                    await db.settings.put({ id: 1, ...data.settings });
                });

                await this.fetchCustomers();
                await this.loadFromLocal();
            } catch (error) {
                console.error("Failed to fetch from server", error);
                if (error.response?.status === 401) {
                    this.needsReAuth = true;
                }
                await this.loadFromLocal();
            }
        },

        async fetchCustomers() {
            let cursor = null;
            let hasMore = true;
            const freshCustomers = [];
            
            // Fetch ALL pages into memory first (don't touch IndexedDB yet)
            while (hasMore) {
                const url = cursor 
                    ? `/api/pos/sync-catalog?cursor=${cursor}` 
                    : '/api/pos/sync-catalog';
                const response = await axios.get(url);
                const page = response.data.data ?? response.data;
                
                if (page.customers && page.customers.length > 0) {
                    freshCustomers.push(...page.customers);
                }
                
                cursor = page.next_cursor;
                hasMore = page.has_more === true && cursor !== null;
            }
            
            await replaceCustomerCatalog(freshCustomers);
        },

        async loadFromLocal() {
            this.services = (await db.services.toArray()).sort((a, b) => b.id - a.id);
            this.serviceTypes = await db.serviceTypes.toArray();
            this.serviceDetails = await db.serviceDetails.toArray();
            this.addons = (await db.addons.toArray()).sort((a, b) => b.id - a.id);
            this.customers = (await getCustomersForCurrentUser()).sort((a, b) => b.id - a.id);
            
            const settings = await db.settings.get(1);
            if(settings) {
                this.settings = settings;
            }
            
            // Hydrate offline cart if exists for this user
            if (window.PosConfig && window.PosConfig.user) {
                const draft = await db.cart.get(window.PosConfig.user.id);
                if (draft) {
                    this.cart = draft.items || [];
                    this.cartAddons = draft.addons || [];
                    this.payments = draft.payments || [];
                    this.discount = draft.discount || 0;
                    this.cartDiscountType = draft.discount_type || null;
                    this.paymentNotes = draft.notes || '';
                    this.cartUuid = draft.cart_uuid || null;
                    this.orderDate = draft.order_date || this.orderDate;
                    this.deliveryDate = draft.delivery_date || this.deliveryDate;
                    if (draft.customer_id !== null && draft.customer_id !== undefined) {
                        this.cartCustomer = this.customers.find(
                            customer => String(customer.id) === String(draft.customer_id)
                        ) || null;
                    } else {
                        this.cartCustomer = null;
                    }
                }
            }
        },
        
        async flushDraftPersistence() {
            await (draftPersistenceByStore.get(this) || Promise.resolve());
        },

        async syncOfflineData() {
            const { runSync } = useSyncEngine();
            return await runSync(this);
        },

        increaseQty(index) {
            if(this.cart[index]) {
                this.cart[index].quantity++;
            }
        },

        decreaseQty(index) {
            if(this.cart[index] && this.cart[index].quantity > 1) {
                this.cart[index].quantity--;
            }
        },

        removeFromCart(index) {
            this.cart.splice(index, 1);
        },

        removeItem(index) {
            this.cart.splice(index, 1);
        },

        duplicateItem(index) {
            if(this.cart[index]) {
                const itemToDuplicate = JSON.parse(JSON.stringify(this.cart[index]));
                this.cart.splice(index + 1, 0, itemToDuplicate);
            }
        }
    }
});
