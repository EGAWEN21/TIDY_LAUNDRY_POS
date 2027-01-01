import { test, expect } from '@playwright/test';


const usesIsolatedServer = !process.env.E2E_BASE_URL;
const email = process.env.E2E_EMAIL || (usesIsolatedServer ? 'admin@admin.com' : null);
const password = process.env.E2E_PASSWORD || (usesIsolatedServer ? '123456' : null);

function requireCredentials() {
    test.skip(!email || !password, 'Set E2E_EMAIL and E2E_PASSWORD for an explicit E2E_BASE_URL target.');
}

async function login(page, loginEmail = email, loginPassword = password) {
    await page.goto('/', { waitUntil: 'domcontentloaded' });
    const signInForm = page.locator('form').filter({ has: page.getByRole('button', { name: /sign in/i }) });
    await signInForm.getByPlaceholder('Email').fill(loginEmail);
    await signInForm.locator('input[type="password"]').fill(loginPassword);
    await signInForm.getByRole('button', { name: /sign in/i }).click();
    await expect(page).toHaveURL(/\/admin\/dashboard/);
}

async function addFirstServiceToCart(page) {
    const firstService = page.locator('button[data-bs-target="#servicetype"]').first();
    await expect(firstService).toBeVisible();
    await firstService.click();

    const serviceTypeModal = page.locator('#servicetype.show');
    await expect(serviceTypeModal).toBeVisible();
    await expect(serviceTypeModal.locator('input[type="checkbox"]:checked').first()).toBeVisible();
    await serviceTypeModal.getByRole('button', { name: 'Save' }).click();

    await expect(serviceTypeModal).toBeHidden();
    await expect(page.locator('table tbody tr').first()).toBeVisible();
}

function cartRows(page) {
    return page.locator('table').filter({
        has: page.getByRole('columnheader', { name: 'Service', exact: true }),
    }).locator('tbody tr');
}

async function failNextSyncQueueWrite(page) {
    await page.evaluate(() => {
        const originalAdd = IDBObjectStore.prototype.add;
        IDBObjectStore.prototype.add = function (...args) {
            if (this.name === 'syncQueue') {
                IDBObjectStore.prototype.add = originalAdd;
                throw new DOMException('E2E simulated storage exhaustion', 'QuotaExceededError');
            }
            return originalAdd.apply(this, args);
        };
    });
}

async function assertCustomerVisibility(page, name, visible) {
    const customerSearch = page.getByPlaceholder('Select A Customer');
    await customerSearch.fill(name);
    const customer = page.getByText(new RegExp(`^${name} -`));
    if (visible) await expect(customer).toBeVisible();
    else await expect(customer).toBeHidden();
    await customerSearch.fill('');
}

async function seedOwnedOfflineWork(page, label) {
    return page.evaluate(async seedLabel => {
        const userId = String(window.PosConfig.user.id);
        const numericUserId = Number(userId);
        const customerId = Number(`${numericUserId}${Date.now().toString().slice(-6)}`);
        const request = indexedDB.open('TidyPOSDatabase');

        await new Promise((resolve, reject) => {
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const transaction = request.result.transaction(['userCustomers', 'syncQueue'], 'readwrite');
                transaction.objectStore('userCustomers').put({
                    id: customerId,
                    user_id: userId,
                    uuid: crypto.randomUUID(),
                    name: `${seedLabel} Customer`,
                    phone: `555${customerId}`,
                    sync_status: 'pending',
                });
                transaction.objectStore('syncQueue').add({
                    user_id: userId,
                    uuid: crypto.randomUUID(),
                    type: 'order',
                    data: { customer_name: `${seedLabel} Queue`, total: 10 },
                    timestamp: Date.now(),
                    status: 'permanent_failure',
                    retry_count: 0,
                });
                transaction.oncomplete = resolve;
                transaction.onerror = () => reject(transaction.error);
            };
        });

        return userId;
    }, label);
}

async function readOfflineStoreCounts(page) {
    return page.evaluate(async () => {
        const request = indexedDB.open('TidyPOSDatabase');
        return new Promise((resolve, reject) => {
            request.onerror = () => reject(request.error);
            request.onsuccess = () => {
                const transaction = request.result.transaction(['userCustomers', 'syncQueue', 'cart'], 'readonly');
                const customers = transaction.objectStore('userCustomers').getAll();
                const queue = transaction.objectStore('syncQueue').getAll();
                const drafts = transaction.objectStore('cart').getAll();
                transaction.oncomplete = () => resolve({
                    customers: customers.result,
                    queue: queue.result,
                    drafts: drafts.result,
                });
                transaction.onerror = () => reject(transaction.error);
            };
        });
    });
}

test.describe('POS route smoke coverage', () => {
    // These tests exercise the Vue/IndexedDB sync engine directly. Avoid making each
    // fresh context precache the application through the single-threaded E2E server.
    test.use({ serviceWorkers: 'block' });
    test('authenticated user can open the online Livewire POS', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/online-pos');
        await expect(page).toHaveURL(/\/admin\/online-pos/);
        await expect(page.locator('[wire\\:id]').first()).toBeVisible();
    });

    test('authenticated user can open the offline Vue/PWA POS shell', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page).toHaveURL(/\/admin\/pos/);
        await expect(page.locator('#pos-app')).toBeVisible();
        await expect(page.getByText('Online', { exact: true })).toBeVisible();
    });

    test('payment void modal records and displays an audited reversal', async ({ page }) => {
        test.setTimeout(90_000);
        test.skip(!usesIsolatedServer, 'This test requires the isolated payment fixture.');
        await page.route(/\.(?:png|jpe?g|gif|webp|woff2?)(?:\?.*)?$/i, route => route.abort());
        await login(page);
        await page.goto('/admin/payments/receipt');

        const originalRow = page.locator('tr').filter({ hasText: 'E2E original receipt' });
        await expect(originalRow).toContainText('E2E-VOID-ORDER');
        await expect(originalRow.getByRole('button', { name: 'Void', exact: true })).toBeVisible();
        await originalRow.getByRole('button', { name: 'Void', exact: true }).click();

        const modal = page.locator('#voidPaymentModal.show');
        await expect(modal).toBeVisible();
        await expect(modal.getByRole('heading', { name: 'Void Payment' })).toBeVisible();
        await expect(modal.getByText('The original payment remains in the audit history. An equal-and-opposite reversal will be recorded.')).toBeVisible();
        await expect(modal.getByLabel('Reason *')).toHaveAttribute('required', '');
        await modal.getByLabel('Reason *').fill('E2E duplicate receipt correction');
        await modal.getByRole('button', { name: 'Record Void Reversal' }).click();

        await expect(modal).toBeHidden();
        await expect(originalRow).toContainText(/Voided by #\d+/);
        await expect(originalRow.getByRole('button', { name: 'Void', exact: true })).toHaveCount(0);

        const reversalRow = page.locator('tr').filter({ hasText: 'Void reversal for payment #' });
        await expect(reversalRow).toContainText(/Reversal of #\d+/);
        await expect(reversalRow).toContainText('Reason: E2E duplicate receipt correction');
        await expect(reversalRow.getByRole('button', { name: 'Void', exact: true })).toHaveCount(0);
    });

    test('customer cache isolates records by signed-in POS user', async ({ page }) => {
        requireCredentials();
        await login(page);

        const sharedCustomerId = 910001;
        const currentCustomer = {
            id: sharedCustomerId,
            uuid: crypto.randomUUID(),
            name: 'Current Cashier Customer',
            phone: '555910001',
            sync_status: 'synced',
        };
        await page.route('**/api/pos/sync-catalog*', async route => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ data: {
                    customers: [currentCustomer],
                    next_cursor: null,
                    has_more: false,
                } }),
            });
        });

        await page.goto('/admin/pos');
        await expect(page.getByPlaceholder('Search services')).toBeVisible();
        await expect.poll(async () => (await readOfflineStoreCounts(page)).customers
            .some(customer => customer.name === currentCustomer.name)).toBe(true);

        const records = await page.evaluate(async ({ sharedCustomerId, currentCustomer }) => {
            const request = indexedDB.open('TidyPOSDatabase');
            return new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const userId = String(window.PosConfig.user.id);
                    const otherUserId = `other-${userId}`;
                    const transaction = request.result.transaction('userCustomers', 'readwrite');
                    const store = transaction.objectStore('userCustomers');
                    store.put({
                        id: sharedCustomerId,
                        user_id: otherUserId,
                        uuid: crypto.randomUUID(),
                        name: 'Other Cashier Private Customer',
                        phone: '555910002',
                        sync_status: 'pending',
                    });
                    const allRequest = store.getAll();
                    transaction.oncomplete = () => resolve({
                        userId,
                        currentCustomer,
                        records: allRequest.result,
                    });
                    transaction.onerror = () => reject(transaction.error);
                };
            });
        }, { sharedCustomerId, currentCustomer });

        expect(records.records.filter(customer => customer.id === sharedCustomerId)).toHaveLength(2);
        expect(records.records.map(customer => customer.user_id)).toContain(records.userId);
        expect(records.records.map(customer => customer.name)).toContain('Other Cashier Private Customer');

        const customerSearch = page.getByPlaceholder('Select A Customer');
        await customerSearch.fill('Cashier');
        await expect(page.getByText('Current Cashier Customer - 555910001')).toBeVisible();
        await expect(page.getByText('Other Cashier Private Customer - 555910002')).toBeHidden();
    });

    test('same-browser account switching isolates and preserves each users offline work', async ({ page }) => {
        test.setTimeout(90_000);
        test.skip(!usesIsolatedServer, 'This test requires the isolated server second-account fixture.');
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.getByPlaceholder('Search services')).toBeVisible();

        const firstUserId = await seedOwnedOfflineWork(page, 'First Account');
        await addFirstServiceToCart(page);
        await expect.poll(async () => (await readOfflineStoreCounts(page)).drafts
            .some(item => String(item.user_id) === firstUserId)).toBe(true);
        await page.reload();
        await expect(cartRows(page)).toHaveCount(1);
        await assertCustomerVisibility(page, 'First Account Customer', true);

        await page.goto('/logout');
        await expect(page).toHaveURL(/\/$/);
        await login(page, 'second-admin@example.com', '123456');
        await page.goto('/admin/pos');
        await expect(page.getByPlaceholder('Search services')).toBeVisible();
        await expect(cartRows(page)).toHaveCount(0);
        await assertCustomerVisibility(page, 'First Account Customer', false);

        const preservedAfterSwitch = await readOfflineStoreCounts(page);
        expect(preservedAfterSwitch.customers.some(item => String(item.user_id) === firstUserId)).toBe(true);
        expect(preservedAfterSwitch.queue.some(item => String(item.user_id) === firstUserId)).toBe(true);
        expect(preservedAfterSwitch.drafts.some(item => String(item.user_id) === firstUserId)).toBe(true);

        const secondUserId = await seedOwnedOfflineWork(page, 'Second Account');
        await addFirstServiceToCart(page);
        await expect.poll(async () => (await readOfflineStoreCounts(page)).drafts
            .some(item => String(item.user_id) === secondUserId)).toBe(true);
        await page.reload();
        await expect(cartRows(page)).toHaveCount(1);
        await assertCustomerVisibility(page, 'Second Account Customer', true);
        await assertCustomerVisibility(page, 'First Account Customer', false);

        await page.goto('/logout');
        await login(page);
        await page.goto('/admin/pos');
        await expect(cartRows(page)).toHaveCount(1);
        await assertCustomerVisibility(page, 'First Account Customer', true);
        await assertCustomerVisibility(page, 'Second Account Customer', false);

        const finalState = await readOfflineStoreCounts(page);
        expect(new Set(finalState.customers.map(item => String(item.user_id)))).toEqual(new Set([firstUserId, secondUserId]));
        expect(new Set(finalState.queue.map(item => String(item.user_id)))).toEqual(new Set([firstUserId, secondUserId]));
        expect(new Set(finalState.drafts.map(item => String(item.user_id)))).toEqual(new Set([firstUserId, secondUserId]));
    });

    test('offline cash order queues in IndexedDB and synchronizes after reconnection', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.locator('#pos-app')).toBeVisible();
        await expect(page.getByPlaceholder('Search services')).toBeVisible();

        await addFirstServiceToCart(page);

        await page.context().setOffline(true);
        await expect(page.getByText('Offline Mode')).toBeVisible();
        await page.getByRole('button', { name: 'Cash' }).click();

        const queuedUuid = await page.waitForFunction(async () => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const database = request.result;
                    const transaction = database.transaction('syncQueue', 'readonly');
                    const store = transaction.objectStore('syncQueue');
                    const cursorRequest = store.openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        if (!cursor) return resolve(null);
                        const value = cursor.value;
                        resolve(value.type === 'order' && value.status === 'pending' ? value.data.uuid : null);
                    };
                };
            });
        }, null, { timeout: 10_000 });

        expect(await queuedUuid.jsonValue()).toMatch(/^[0-9a-f-]{36}$/i);
        const uuid = await queuedUuid.jsonValue();
        const queuedPayload = await page.evaluate(async (orderUuid) => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const database = request.result;
                    const transaction = database.transaction('syncQueue', 'readonly');
                    const store = transaction.objectStore('syncQueue');
                    const cursorRequest = store.openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        if (!cursor) return resolve(null);
                        const value = cursor.value;
                        resolve(value.type === 'order' && value.data.uuid === orderUuid ? value.data : null);
                    };
                };
            });
        }, uuid);

        const syncResponse = page.waitForResponse(response =>
            response.url().includes('/api/pos/sync-orders') && response.request().method() === 'POST'
        );

        await page.context().setOffline(false);
        const response = await syncResponse;
        expect(response.ok()).toBeTruthy();
        const responseBody = await response.json();
        const body = responseBody.data ?? responseBody;
        expect(body.synced_orders).toHaveProperty(uuid);
        const firstServerId = body.synced_orders[uuid];

        const replay = await page.evaluate(async (order) => {
            const response = await fetch('/api/pos/sync-orders', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'Authorization': `Bearer ${window.PosConfig.apiToken}`,
                },
                body: JSON.stringify({ orders: [order] }),
            });
            const responseBody = await response.json();
            return { status: response.status, body: responseBody.data ?? responseBody };
        }, queuedPayload);

        expect(replay.status).toBe(200);
        expect(replay.body.synced_orders[uuid]).toBe(firstServerId);
        expect(replay.body.failed).not.toHaveProperty(uuid);

        await expect.poll(async () => page.evaluate(async (orderUuid) => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const database = request.result;
                    const transaction = database.transaction('syncQueue', 'readonly');
                    const store = transaction.objectStore('syncQueue');
                    const cursorRequest = store.openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        if (!cursor) return resolve(false);
                        const value = cursor.value;
                        resolve(value.type === 'order' && value.data.uuid === orderUuid);
                    };
                };
            });
        }, uuid)).toBe(false);
    });

    test('reload restores the complete draft before checkout queues it', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.getByPlaceholder('Search services')).toBeVisible();
        await addFirstServiceToCart(page);
        await expect.poll(async () => (await readOfflineStoreCounts(page)).drafts.length).toBe(1);

        const expected = await page.evaluate(async () => {
            const uuid = crypto.randomUUID();
            const userId = String(window.PosConfig.user.id);
            const customer = {
                id: Date.now(),
                user_id: userId,
                uuid: crypto.randomUUID(),
                name: 'Reload Draft Customer',
                phone: `555${Date.now()}`,
                sync_status: 'synced',
            };
            const request = indexedDB.open('TidyPOSDatabase');

            return new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const database = request.result;
                    const transaction = database.transaction(['userCustomers', 'cart'], 'readwrite');
                    const customers = transaction.objectStore('userCustomers');
                    const drafts = transaction.objectStore('cart');
                    const userId = window.PosConfig.user.id;
                    const draftRequest = drafts.get(userId);

                    draftRequest.onsuccess = () => {
                        const draft = draftRequest.result;
                        draft.items[0].quantity = 2;
                        draft.items[0].color_code = 'Blue';
                        draft.cart_uuid = uuid;
                        draft.customer_id = customer.id;
                        draft.addons = [{ id: 987654, addon_name: 'Reload Addon', price: 4.5 }];
                        draft.payments = [{
                            payment_type: '2',
                            payment_type_name: 'UPI',
                            amount: 5,
                            notes: 'Reload payment note',
                        }];
                        draft.discount = 3;
                        draft.discount_type = 'fixed';
                        draft.notes = 'Reload order note';
                        draft.order_date = '2026-08-14';
                        draft.delivery_date = '2026-08-16';
                        customers.put(customer);
                        drafts.put(draft);
                    };
                    transaction.oncomplete = () => resolve({ uuid, customer });
                    transaction.onerror = () => reject(transaction.error);
                };
            });
        });

        await page.route('**/api/pos/sync-catalog*', async route => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ data: {
                    customers: [expected.customer],
                    next_cursor: null,
                    has_more: false,
                } }),
            });
        });
        await page.reload();
        await expect(page.getByText('Reload Draft Customer', { exact: true })).toBeVisible();
        await page.context().setOffline(true);
        await expect(page.getByText('Offline Mode')).toBeVisible();
        await expect(page.locator('table tbody tr').first()).toBeVisible();

        const restoredDraft = (await readOfflineStoreCounts(page)).drafts[0];
        expect(restoredDraft).toMatchObject({
            cart_uuid: expected.uuid,
            customer_id: expected.customer.id,
            discount: 3,
            discount_type: 'fixed',
            notes: 'Reload order note',
            order_date: '2026-08-14',
            delivery_date: '2026-08-16',
        });
        expect(restoredDraft.items[0]).toMatchObject({ quantity: 2, color_code: 'Blue' });
        expect(restoredDraft.addons[0]).toMatchObject({ addon_name: 'Reload Addon', price: 4.5 });
        expect(restoredDraft.payments[0]).toMatchObject({ notes: 'Reload payment note', amount: 5 });

        await page.getByRole('button', { name: 'Save', exact: true }).click();

        await expect.poll(async () => {
            const state = await readOfflineStoreCounts(page);
            return state.queue.find(item => item.type === 'order')?.data ?? null;
        }).toMatchObject({
            uuid: expected.uuid,
            customer_id: expected.customer.id,
            customer_name: expected.customer.name,
            phone_number: expected.customer.phone,
            order_date: '2026-08-14',
            delivery_date: '2026-08-16',
            discount: 3,
            note: 'Reload order note',
            details: [{ service_quantity: 2, color_code: 'Blue' }],
            addons: [{ addon_id: 987654, addon_name: 'Reload Addon', addon_price: 4.5 }],
            payments: [{ payment_type_name: 'UPI', amount: 5, notes: 'Reload payment note' }],
        });

        expect((await readOfflineStoreCounts(page)).drafts).toHaveLength(0);
    });

    test('double checkout creates one durable order and retires its draft', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.getByPlaceholder('Search services')).toBeVisible();
        await addFirstServiceToCart(page);
        await page.context().setOffline(true);
        await expect(page.getByText('Offline Mode')).toBeVisible();

        await page.getByRole('button', { name: 'Cash' }).dblclick();

        await expect.poll(async () => page.evaluate(async () => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const transaction = request.result.transaction(['syncQueue', 'cart'], 'readonly');
                    const queueRequest = transaction.objectStore('syncQueue').getAll();
                    const cartRequest = transaction.objectStore('cart').getAll();
                    transaction.oncomplete = () => resolve({
                        orders: queueRequest.result.filter(item => item.type === 'order').length,
                        drafts: cartRequest.result.length,
                    });
                    transaction.onerror = () => reject(transaction.error);
                };
            });
        })).toEqual({ orders: 1, drafts: 0 });
    });

    test('failed queue write rolls back checkout and preserves the cart draft', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.getByPlaceholder('Search services')).toBeVisible();
        await addFirstServiceToCart(page);
        await page.context().setOffline(true);
        await expect(page.getByText('Offline Mode')).toBeVisible();

        await expect.poll(async () => (await readOfflineStoreCounts(page)).drafts.length).toBe(1);
        await failNextSyncQueueWrite(page);
        await page.getByRole('button', { name: 'Cash' }).click();

        await expect(page.getByText('Order was not saved locally. Your cart is still available; free storage and try again.')).toBeVisible();
        await expect(page.locator('table tbody tr').first()).toBeVisible();

        const state = await readOfflineStoreCounts(page);
        expect(state.queue.filter(item => item.type === 'order')).toHaveLength(0);
        expect(state.drafts).toHaveLength(1);
        expect(state.drafts[0].items).toHaveLength(1);
    });

    test('failed customer queue write rolls back the customer and preserves form input', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.getByPlaceholder('Search services')).toBeVisible();
        await page.context().setOffline(true);
        await expect(page.getByText('Offline Mode')).toBeVisible();

        const uniquePhone = `555${Date.now()}`;
        await page.locator('button[data-bs-target="#addcustomer"]').click();
        const modal = page.locator('#addcustomer.show');
        await expect(modal).toBeVisible();
        await modal.getByPlaceholder('Enter Name').fill('Storage Failure Customer');
        await modal.getByPlaceholder('Enter Phone').fill(uniquePhone);

        await failNextSyncQueueWrite(page);
        await modal.getByRole('button', { name: 'Save' }).click();

        await expect(page.getByText('Customer was not saved locally. Your entered details are still available; free storage and try again.')).toBeVisible();
        await expect(modal).toBeVisible();
        await expect(modal.getByPlaceholder('Enter Name')).toHaveValue('Storage Failure Customer');
        await expect(modal.getByPlaceholder('Enter Phone')).toHaveValue(uniquePhone);

        const state = await readOfflineStoreCounts(page);
        expect(state.customers.filter(customer => customer.phone === uniquePhone)).toHaveLength(0);
        expect(state.queue.filter(item => item.type === 'customer' && item.data?.phone === uniquePhone)).toHaveLength(0);
    });

    test('customer synchronization maps dependent orders before order submission', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.locator('#pos-app')).toBeVisible();
        await page.context().setOffline(true);
        await expect(page.getByText('Offline Mode')).toBeVisible();

        const ids = await page.evaluate(async () => {
            const localUuid = crypto.randomUUID();
            const orderUuid = crypto.randomUUID();
            const localId = Date.now();
            const userId = String(window.PosConfig.user.id);
            const customer = {
                id: localId,
                user_id: userId,
                uuid: localUuid,
                name: 'Mapped E2E Customer',
                phone: `555${Date.now()}`,
                sync_status: 'pending',
            };
            const request = indexedDB.open('TidyPOSDatabase');
            await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const transaction = request.result.transaction(['userCustomers', 'syncQueue'], 'readwrite');
                    transaction.objectStore('userCustomers').add(customer);
                    transaction.objectStore('syncQueue').add({
                        user_id: userId,
                        uuid: localUuid,
                        type: 'customer',
                        data: customer,
                        timestamp: Date.now(),
                        status: 'pending',
                        retry_count: 0,
                    });
                    transaction.objectStore('syncQueue').add({
                        user_id: userId,
                        uuid: orderUuid,
                        type: 'order',
                        data: {
                            uuid: orderUuid,
                            customer_id: localId,
                            customer_name: customer.name,
                            phone_number: customer.phone,
                            new_customer: customer,
                            total: 0,
                        },
                        timestamp: Date.now(),
                        status: 'pending',
                        retry_count: 0,
                    });
                    transaction.oncomplete = resolve;
                    transaction.onerror = () => reject(transaction.error);
                };
            });
            return {
                localUuid,
                orderUuid,
                localId,
                customerName: customer.name,
                customerPhone: customer.phone,
            };
        });

        const serverId = 900001;
        const canonicalUuid = crypto.randomUUID();
        let submittedOrder = null;
        await page.route('**/api/pos/sync-customers', async route => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ data: {
                    synced_customers: { [ids.localUuid]: serverId },
                    canonical_customer_uuids: { [ids.localUuid]: canonicalUuid },
                    failed: {},
                } }),
            });
        });
        await page.route('**/api/pos/sync-orders', async route => {
            submittedOrder = route.request().postDataJSON().orders[0];
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    synced_orders: { [ids.orderUuid]: 700001 },
                    requires_approval: { [ids.orderUuid]: false },
                    failed: {},
                }),
            });
        });
        await page.route('**/api/pos/sync-catalog*', async route => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ data: {
                    customers: [{
                        id: serverId,
                        uuid: canonicalUuid,
                        name: ids.customerName,
                        phone: ids.customerPhone,
                        sync_status: 'synced',
                    }],
                    next_cursor: null,
                    has_more: false,
                } }),
            });
        });

        await page.context().setOffline(false);
        await expect.poll(() => submittedOrder).not.toBeNull();
        expect(submittedOrder.customer_id).toBe(serverId);
        expect(submittedOrder.new_customer).toBeNull();

        const customerState = await page.evaluate(async ({ serverId, canonicalUuid, localId }) => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const userId = String(window.PosConfig.user.id);
                    const transaction = request.result.transaction('userCustomers', 'readonly');
                    const serverRequest = transaction.objectStore('userCustomers').get([userId, serverId]);
                    const localRequest = transaction.objectStore('userCustomers').get([userId, localId]);
                    transaction.oncomplete = () => resolve({
                        canonicalUuid: serverRequest.result?.uuid,
                        syncStatus: serverRequest.result?.sync_status,
                        localExists: Boolean(localRequest.result),
                    });
                    transaction.onerror = () => reject(transaction.error);
                };
            });
        }, { serverId, canonicalUuid, localId: ids.localId });

        expect(customerState).toEqual({
            canonicalUuid,
            syncStatus: 'synced',
            localExists: false,
        });
    });

    test('legacy offline work requires explicit review before account adoption', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.locator('#pos-app')).toBeVisible();
        await page.context().setOffline(true);
        await expect(page.getByText('Offline Mode')).toBeVisible();

        const legacy = await page.evaluate(async () => {
            const uuid = crypto.randomUUID();
            const request = indexedDB.open('TidyPOSDatabase');
            const id = await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const transaction = request.result.transaction('syncQueue', 'readwrite');
                    const addRequest = transaction.objectStore('syncQueue').add({
                        type: 'order',
                        data: {
                            uuid,
                            customer_name: 'Legacy Device Customer',
                            total: 45,
                            details: [],
                            addons: [],
                            payments: [],
                        },
                        timestamp: Date.now(),
                        status: 'pending',
                        retry_count: 0,
                        legacy_unassigned: true,
                    });
                    addRequest.onsuccess = () => resolve(addRequest.result);
                    transaction.onerror = () => reject(transaction.error);
                };
            });
            return { id, uuid, userId: String(window.PosConfig.user.id) };
        });

        await page.getByRole('button', { name: 'Open Sync Manager' }).click();
        await expect(page.getByText('Legacy offline work found on this device')).toBeVisible();
        await expect(page.getByText('Legacy Device Customer - $45')).toBeVisible();
        await expect(page.getByText('Recovery needed')).toBeVisible();

        page.once('dialog', dialog => dialog.accept());
        await page.getByRole('button', { name: 'Recover', exact: true }).click();
        await expect(page.getByText('Recovered from an older TidyPOS queue')).toBeVisible();
        await expect(page.getByText('Recovery needed')).toBeHidden();

        const recovered = await page.evaluate(async id => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const transaction = request.result.transaction('syncQueue', 'readonly');
                    const itemRequest = transaction.objectStore('syncQueue').get(id);
                    itemRequest.onsuccess = () => resolve(itemRequest.result);
                    itemRequest.onerror = () => reject(itemRequest.error);
                };
            });
        }, legacy.id);

        expect(recovered).toMatchObject({
            user_id: legacy.userId,
            uuid: legacy.uuid,
            legacy_unassigned: false,
            claimed_from_legacy: true,
            claimed_by: legacy.userId,
            status: 'pending',
        });
        expect(recovered.claimed_at).toBeTruthy();
    });

    test('failed offline sync retains the queue and recovers on retry', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.locator('#pos-app')).toBeVisible();
        await expect(page.getByPlaceholder('Search services')).toBeVisible();

        await addFirstServiceToCart(page);
        await page.context().setOffline(true);
        await expect(page.getByText('Offline Mode')).toBeVisible();
        await page.getByRole('button', { name: 'Cash' }).click();

        const queuedUuid = await page.waitForFunction(async () => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const database = request.result;
                    const transaction = database.transaction('syncQueue', 'readonly');
                    const cursorRequest = transaction.objectStore('syncQueue').openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        if (!cursor) return resolve(null);
                        const value = cursor.value;
                        resolve(value.type === 'order' && value.status === 'pending' ? value.data.uuid : null);
                    };
                };
            });
        }, null, { timeout: 10_000 });
        const uuid = await queuedUuid.jsonValue();
        expect(uuid).toMatch(/^[0-9a-f-]{36}$/i);

        let failedOnce = false;
        await page.route('**/api/pos/sync-orders', async route => {
            if (!failedOnce) {
                failedOnce = true;
                await route.fulfill({
                    status: 503,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'E2E forced temporary failure' }),
                });
                return;
            }
            await route.continue();
        });

        const failedResponse = page.waitForResponse(response =>
            response.url().includes('/api/pos/sync-orders') && response.status() === 503
        );
        await page.context().setOffline(false);
        await failedResponse;

        await expect.poll(async () => page.evaluate(async orderUuid => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const database = request.result;
                    const transaction = database.transaction('syncQueue', 'readonly');
                    const cursorRequest = transaction.objectStore('syncQueue').openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        if (!cursor) return resolve(null);
                        const value = cursor.value;
                        resolve(value.data?.uuid === orderUuid
                            ? { status: value.status, retryCount: value.retry_count, error: value.error_message, nextRetryAt: value.next_retry_at }
                            : null);
                    };
                };
            });
        }, uuid)).toMatchObject({
            status: 'retryable_failure',
            retryCount: 1,
            error: 'E2E forced temporary failure',
        });

        const retryMetadata = await page.evaluate(async orderUuid => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const database = request.result;
                    const transaction = database.transaction('syncQueue', 'readonly');
                    const cursorRequest = transaction.objectStore('syncQueue').openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        if (!cursor) return resolve(null);
                        resolve(cursor.value.data?.uuid === orderUuid ? cursor.value.next_retry_at : null);
                    };
                };
            });
        }, uuid);
        expect(retryMetadata).toBeGreaterThan(Date.now());

        // Release the deliberate backoff so this test can verify recovery without waiting 30 seconds.
        await page.evaluate(async orderUuid => {
            const request = indexedDB.open('TidyPOSDatabase');
            await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const database = request.result;
                    const transaction = database.transaction('syncQueue', 'readwrite');
                    const store = transaction.objectStore('syncQueue');
                    const cursorRequest = store.openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        if (!cursor) return resolve();
                        if (cursor.value.data?.uuid === orderUuid) {
                            cursor.value.next_retry_at = 0;
                            store.put(cursor.value);
                        }
                        resolve();
                    };
                };
            });
        }, uuid);

        const recoveredResponse = page.waitForResponse(response =>
            response.url().includes('/api/pos/sync-orders') && response.ok()
        );
        await page.reload();
        const response = await recoveredResponse;
        expect(response.ok()).toBeTruthy();

        await expect.poll(async () => page.evaluate(async orderUuid => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const database = request.result;
                    const transaction = database.transaction('syncQueue', 'readonly');
                    const cursorRequest = transaction.objectStore('syncQueue').openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        if (!cursor) return resolve(false);
                        resolve(cursor.value.data?.uuid === orderUuid);
                    };
                };
            });
        }, uuid)).toBe(false);
    });

    test('synchronizes six queued orders in batches of five and isolates item failures', async ({ page }) => {
        test.setTimeout(60_000);
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.locator('#pos-app')).toBeVisible();

        // Go offline before inserting queue records so no background sync can
        // consume a batch before the route interceptor is installed.
        await page.context().setOffline(true);
        await expect(page.getByText('Offline Mode')).toBeVisible();

        const queuedUuids = await page.evaluate(async () => {
            const userId = String(window.PosConfig.user.id);
            const uuids = Array.from({ length: 6 }, (_, index) => `e2e-batch-${Date.now()}-${index}`);
            const request = indexedDB.open('TidyPOSDatabase');
            await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const database = request.result;
                    const transaction = database.transaction('syncQueue', 'readwrite');
                    const store = transaction.objectStore('syncQueue');
                    for (const uuid of uuids) {
                        store.add({
                            user_id: userId,
                            uuid,
                            type: 'order',
                            data: { uuid, customer_name: 'E2E Batch Customer', total: 10 },
                            timestamp: Date.now(),
                            status: 'pending',
                            retry_count: 0
                        });
                    }
                    transaction.oncomplete = resolve;
                    transaction.onerror = () => reject(transaction.error);
                };
            });
            return uuids;
        });

        // Drive synchronization through the same reconnection event used in production.
        // Reloading can race with service-worker activation and an initialization sync.
        const requests = [];
        await page.context().route('**/api/pos/sync-orders', async route => {
            const payload = route.request().postDataJSON();
            requests.push(payload.orders);
            const failedUuid = queuedUuids[1];
            const syncedOrders = {};
            const failed = {};
            for (const order of payload.orders) {
                if (order.uuid === failedUuid) {
                    failed[order.uuid] = 'E2E validation failure';
                } else {
                    syncedOrders[order.uuid] = `server-${order.uuid}`;
                }
            }
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    success: true,
                    message: 'Orders synchronized.',
                    data: { synced_orders: syncedOrders, requires_approval: {}, failed }
                })
            });
        });

        await page.context().setOffline(false);
        await expect.poll(
            () => requests.length,
            { timeout: 30_000 },
        ).toBe(2);

        expect(requests.map(batch => batch.length)).toEqual([5, 1]);
        expect(requests.flat().map(order => order.uuid)).toEqual(queuedUuids);

        const queueState = await page.evaluate(async uuids => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const database = request.result;
                    const transaction = database.transaction('syncQueue', 'readonly');
                    const store = transaction.objectStore('syncQueue');
                    const result = [];
                    const cursorRequest = store.openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        if (!cursor) return resolve(result);
                        if (uuids.includes(cursor.value.data?.uuid)) {
                            result.push({ uuid: cursor.value.data.uuid, status: cursor.value.status, error: cursor.value.error_message });
                        }
                        cursor.continue();
                    };
                };
            });
        }, queuedUuids);

        expect(queueState).toEqual([{
            uuid: queuedUuids[1],
            status: 'permanent_failure',
            error: 'E2E validation failure'
        }]);
    });

    test('expired POS token preserves queue and resumes after re-authentication', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.locator('#pos-app')).toBeVisible();
        await expect(page.getByPlaceholder('Search services')).toBeVisible();

        await addFirstServiceToCart(page);
        await page.context().setOffline(true);
        await expect(page.getByText('Offline Mode')).toBeVisible();
        await page.getByRole('button', { name: 'Cash' }).click();

        const queuedUuid = await page.waitForFunction(async () => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const transaction = request.result.transaction('syncQueue', 'readonly');
                    const cursorRequest = transaction.objectStore('syncQueue').openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        resolve(cursor && cursor.value.type === 'order' ? cursor.value.data.uuid : null);
                    };
                };
            });
        }, null, { timeout: 10_000 });
        const uuid = await queuedUuid.jsonValue();
        expect(uuid).toMatch(/^[0-9a-f-]{36}$/i);

        let rejectedOnce = false;
        await page.route('**/api/pos/sync-orders', async route => {
            if (!rejectedOnce) {
                rejectedOnce = true;
                await route.fulfill({
                    status: 401,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'Unauthenticated' }),
                });
                return;
            }
            await route.continue();
        });

        const rejectedResponse = page.waitForResponse(response =>
            response.url().includes('/api/pos/sync-orders') && response.status() === 401
        );
        await page.context().setOffline(false);
        await rejectedResponse;
        await expect(page.getByText('Session Expired')).toBeVisible();
        await expect(page.getByText('Please verify your identity to securely resume synchronization.')).toBeVisible();

        const retained = await page.evaluate(async orderUuid => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const transaction = request.result.transaction('syncQueue', 'readonly');
                    const cursorRequest = transaction.objectStore('syncQueue').openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        resolve(Boolean(cursor && cursor.value.data?.uuid === orderUuid));
                    };
                };
            });
        }, uuid);
        expect(retained).toBe(true);

        const resumedResponse = page.waitForResponse(response =>
            response.url().includes('/api/pos/sync-orders') && response.ok()
        );
        await page.locator('.reauth-modal input[type="password"]').fill(password);
        await page.getByRole('button', { name: 'Unlock & Resume' }).click();
        await expect(page.getByText('Session Expired')).toBeHidden();
        await resumedResponse;

        await expect.poll(async () => page.evaluate(async orderUuid => {
            const request = indexedDB.open('TidyPOSDatabase');
            return await new Promise((resolve, reject) => {
                request.onerror = () => reject(request.error);
                request.onsuccess = () => {
                    const transaction = request.result.transaction('syncQueue', 'readonly');
                    const cursorRequest = transaction.objectStore('syncQueue').openCursor();
                    cursorRequest.onsuccess = () => {
                        const cursor = cursorRequest.result;
                        resolve(Boolean(cursor && cursor.value.data?.uuid === orderUuid));
                    };
                };
            });
        }, uuid)).toBe(false);
    });

});

test.describe('POS service worker coverage', () => {
    test.use({ serviceWorkers: 'allow' });

    test('offline POS registers its service worker without changing online POS route', async ({ page }) => {
        requireCredentials();
        await login(page);
        await page.goto('/admin/pos');
        await expect(page.locator('#pos-app')).toBeVisible();
        await expect.poll(async () => {
            try {
                return await page.evaluate(async () => {
                    if (!('serviceWorker' in navigator)) return false;
                    const registrations = await navigator.serviceWorker.getRegistrations();
                    return registrations.some(registration => registration.active?.scriptURL.endsWith('/sw.js'));
                });
            } catch {
                return false;
            }
        }, { timeout: 30_000 }).toBe(true);
    });
});
