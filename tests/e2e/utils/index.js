/**
 * External dependencies
 */
import { fillBillingCheckoutBlocks } from '@woocommerce/e2e-utils-playwright';

/**
 * Internal dependencies
 */
import {customer} from "../config";
import {expect} from "@playwright/test";

/**
 * Change the currency
 *
 * @param {Page} page
 * @param {string} currency
 * @return {Promise<void>}
 */
export async function changeCurrency( {page, currency} ) {
	const waitForURLPromise = page.waitForURL( '**/wp-admin/admin.php?page=wc-settings&tab=general' );
	await page.goto( '/wp-admin/admin.php?page=wc-settings&tab=general' );
	const currencySelectorLocator = await page.getByLabel( 'Currency ', {exact: true} );
	const selectedCurrency = await currencySelectorLocator.getAttribute( 'value' );

	// Change currency if not already set.
	if ( selectedCurrency !== currency ) {
		await currencySelectorLocator.selectOption( currency );
		const submitButtonLocator = await page.locator( 'text=Save changes' );
		await submitButtonLocator.click( { force: true } );
		await waitForURLPromise;
	}
}

/**
 * Empty the cart using the mini cart.
 *
 * @param {Page} page The Playwright page object.
 * @return {Promise<void>}
 */
export async function emptyCart( {page} ) {
	await page.goto( '/shop/' );

	const miniCartLocator = page.locator( '.wc-block-mini-cart' );
	const siteHeaderCartLocator = page.locator( '.site-header-cart' );
	const cart = await miniCartLocator.or( siteHeaderCartLocator );

	expect( cart ).toBeVisible();

	const isMiniCartVisible = await miniCartLocator.isVisible();
	if ( isMiniCartVisible ) {
		const showMiniCartButton = await cart.getByRole( 'button', {name: 'Number of items in the cart:'});
		if ( showMiniCartButton.getAttribute( 'aria-label' ) === 'Number of items in the cart: 0' ) {
			// Cart is already empty.
			return;
		}

		await showMiniCartButton.click();

		const cartDrawer = await page.locator('.wp-block-woocommerce-mini-cart-contents');
		expect( cartDrawer ).toBeVisible();

		const initialRemoveButtons = await cartDrawer.getByRole('button', {name:/^Remove .+ from cart$/});
		const initialRemoveButtonsCount = initialRemoveButtons.length;
		let removedCount = 0;

		while ( removedCount < initialRemoveButtonsCount ) {
			const firstRemoveButton = await cartDrawer.getByRole('button', {name:/^Remove .+ from cart$/}).first();
			await firstRemoveButton.click();
			await page.waitForLoadState('networkidle');
			removedCount++;
		}

		const closeCartButton = await cartDrawer.getByRole('button', {name:'Close'});
		await closeCartButton.click();
	} else {
		const cartItemCount = await getCartHeaderItemCount( {siteHeaderCartLocator} );
		if ( cartItemCount === 0 ) {
			return;
		}

		for ( let i = 0; i < cartItemCount; i++ ) {
			// Hover over the cart to show the cart contents.
			await siteHeaderCartLocator.hover();

			const removeButton = await siteHeaderCartLocator.getByRole( 'button', {name: /^Remove .+ from cart$/i } ).last();
			await removeButton.click();
			await page.waitForLoadState('networkidle');

			if ( 0 === await getCartHeaderItemCount( {siteHeaderCartLocator} ) ){
				return;
			}

			await siteHeaderCartLocator.blur();
		}
	}
}

/**
 * Helper function to get the item count from the cart in the classic site header.
 *
 * @param {Locator} siteHeaderCartLocator The locator for the site header cart.
 * @returns {Promise<{number}>} The item count.
 */
async function getCartHeaderItemCount( {siteHeaderCartLocator} ) {
	const itemCountEl = await siteHeaderCartLocator.getByText( /^\d+ items?$/ );
	const itemCountText = await itemCountEl.textContent();
	if ( ! itemCountText ) {
		return 0;
	}
	const match = itemCountText.match( /^(\d+) item/ );
	if ( ! match ) {
		return 0;
	}
	return parseInt( match[1], 10 );
}

/**
 * Go to the payfast settings page
 * @param {Page} page
 * @return {Promise<void>}
 */
export async function gotoPayfastSettingPage( {page} ) {
	await page.goto( '/wp-admin/admin.php?page=wc-settings&tab=checkout&section=wc_gateway_payfast', {waitUntil: 'networkidle'} );
}

/**
 * Edit the payfast setting
 * @param {Page} page
 * @param {Object} setting
 * @return {Promise<void>}
 *
 * TODO: Save setting only if value is different from the current value
 */
export async function editPayfastSetting( {page, settings} ) {
	await gotoPayfastSettingPage( {page} );

	for ( const settingId in settings ) {
		switch ( settingId ) {
			case 'toggle_payment_gateway':
				const togglePaymentGatewaySettingLocator = await page.getByLabel( 'Enable/Disable' );

				if ( settings.toggle_payment_gateway ) {
					await togglePaymentGatewaySettingLocator.check( { force: true } );
				} else {
					await togglePaymentGatewaySettingLocator.uncheck( { force: true } );
				}
				break;

			case 'title':
				const titleSettingLocator = await page.getByLabel( 'Title', {exact: true} );
				await titleSettingLocator.fill( settings.title );
				break;

			case 'description':
				const descriptionSettingLocator = await page.getByLabel( 'Description', {exact: true} );
				await descriptionSettingLocator.fill( settings.description );
				break;

			case 'merchant_id':
				const merchantIdSettingLocator = await page.getByLabel( 'Merchant ID', {exact: true} );
				await merchantIdSettingLocator.clear();
				await merchantIdSettingLocator.fill( settings.merchant_id );
				break;

			case 'merchant_key':
				const merchantKeySettingLocator = await page.getByLabel( 'Merchant Key', {exact: true} );
				await merchantKeySettingLocator.clear();
				await merchantKeySettingLocator.fill( settings.merchant_key );
				break;

			case 'passphrase':
				const passphraseSettingLocator = await page.getByLabel( 'Passphrase', {exact: true} );
				await passphraseSettingLocator.clear();
				await passphraseSettingLocator.fill( settings.passphrase );
				break;

			case 'send_debug_emails':
				const sendDebugEmailsSettingLocator = await page.getByLabel( 'Send Debug Emails' );
				if ( settings.send_debug_emails ) {
					await sendDebugEmailsSettingLocator.check( { force: true } );
				} else {
					await sendDebugEmailsSettingLocator.uncheck( { force: true } );
				}
				break;

			case 'enable_logging':
				const enableLoggingSettingLocator = await page.getByLabel( 'Enable Logging' );
				if ( settings.enable_logging ) {
					await enableLoggingSettingLocator.check( { force: true } );
				} else {
					await enableLoggingSettingLocator.uncheck( { force: true } );
				}
				break;
		}
	}

	const submitButtonLocator = await page.locator( 'text=Save changes' );
	if ( await submitButtonLocator.isEnabled() ) {
		const waitForURLPromise = page.waitForURL(
			'**/wp-admin/admin.php?page=wc-settings&tab=checkout&section=wc_gateway_payfast' );
		await submitButtonLocator.click( { force: true } );
		await waitForURLPromise;
		await expect(page.getByText('Your settings have been saved.')).toBeVisible();
	}
}

/**
 * Add a product to cart
 *
 * @param {Page} page
 * @param {string} productUrl
 * @return {Promise<void>}
 */
export async function addProductToCart( {page, productUrl} ) {
	await page.goto( productUrl );
	await page.click( 'text=Add to cart' );
}

/**
 * Clear email Logs
 *
 * @param {Page} page
 */
export async function clearEmailLogs( {page} ) {
	const pageUrl = process.env.baseURL;
	const result = await page.evaluate(
		async ( pageUrl ) => {
			const response = await fetch(
				`${pageUrl}/wp-json/e2e-wc/v1/flush-all-emails`,
				{method: 'DELETE'}
			);
			return await response.json();
		}, pageUrl );

	await expect( result ).toBeTruthy();
}

/**
 * Go to the email log page, and ensure that the upsell dialog does not mask the page.
 *
 * @param {Page} page The Playwright page object.
 * @return {Promise<void>}
 */
export async function goToEmailLogPage( {page} ) {
	// Ensure we don't see the upsell dialog.
	await page.localStorage.setItem( 'emaillog_upsell_timestamp', Math.floor( ( Date.now() / 1000 ) - 20 ).toString() );
	await page.goto( '/wp-admin/admin.php?page=email-log' );
}

/**
 * Clear WooCommerce Logs
 *
 * @param {Page} page
 */
export async function clearWooCommerceLogs( {page} ) {
	const pageUrl = process.env.baseURL;
	const result = await page.evaluate(
		async ( pageUrl ) => {
			const response = await fetch(
				`${pageUrl}/wp-json/e2e-wc/v1/flush-all-logs`,
				{method: 'DELETE'}
			);
			return await response.json();
		}, pageUrl );

	await expect( result ).toBeTruthy();
}

/**
 * Get subscriptions related to an order.
 *
 * @param {Page} page
 * @param {string} orderId
 * @return {Promise<Array>} Related subscriptions.
 */
export async function getOrderSubscriptions( {page, orderId} ) {
	const pageUrl = process.env.baseURL;

	return page.evaluate(
		async ( {pageUrl, orderId} ) => {
			const response = await fetch(
				`${pageUrl}/wp-json/e2e-wc/v1/orders/${orderId}/subscriptions`
			);

			return response.json();
		},
		{pageUrl, orderId}
	);
}

/**
 * Process a subscription renewal through the admin scheduled-payment flow.
 *
 * @param {Page} page
 * @param {string} subscriptionId
 * @return {Promise<Object>} Renewal result.
 */
export async function renewSubscriptionByAdmin( {page, subscriptionId} ) {
	const pageUrl = process.env.baseURL;
	const result = await page.evaluate(
		async ( {pageUrl, subscriptionId} ) => {
			const response = await fetch(
				`${pageUrl}/wp-json/e2e-wc/v1/subscriptions/${subscriptionId}/admin-renewal`,
				{method: 'POST'}
			);

			return {
				ok: response.ok,
				status: response.status,
				body: await response.json(),
			};
		},
		{pageUrl, subscriptionId}
	);

	expect( result.ok, JSON.stringify( result.body ) ).toBeTruthy();

	return result.body;
}

/**
 * Process one-time order with block checkout page.
 *
 * @param {Page} page
 * @param {string} productUrl
 *
 * @return {Promise<string>} Order ID
 */
export async function processOneTimeOrderWithBlockCheckout( {page, productUrl} ) {
	let waitForURL;

	await addProductToCart( {page, productUrl} );
	await page.goto( '/checkout/' , { waitUntil: 'networkidle' });
	await fillBillingDetails(page, customer.billing, true);

	// Check if Payfast payment method is visible & place order
	const payfastPaymentMethod = await page.locator( 'label[for="radio-control-wc-payment-method-options-payfast"]' );
	await payfastPaymentMethod.click();
	await page.getByRole( 'button', {name: 'Place order'} ).click();
	await page.waitForLoadState('domcontentloaded');

	// Pay on Payfast checkout page.
	waitForURL = page.waitForURL( /\/order-received\// );
	const payfastCompletePaymentButton = await page.locator( 'button#pay-with-wallet' );
	await payfastCompletePaymentButton.click();
	await waitForURL;

	return page.url().split( 'order-received/' )[1].split( '/' )[0];
}

/**
 * Verify order status is processing.
 *
 * @param {Page} page
 * @param {string} orderId
 * @return {Promise<void>}
 */
export async function verifyOrderStatusIsProcessing( {page, orderId} ) {
	let waitForURL;

	// Validate order status.
	// Order should be in processing state.
	await goToOrderEditPage( {page, orderId} );
	const orderStatus = await page.locator( 'select[name="order_status"]' );
	await expect( await orderStatus.evaluate( el => el.value ) ).toBe( 'wc-processing' );
}

/**
 * Goto order edit page.
 *
 * @param {Page} page
 * @param {string} orderId
 * @return {Promise<void>}
 */
export async function goToOrderEditPage( {page, orderId} ){
	await page.goto( `/wp-admin/admin.php?page=wc-orders&action=edit&id=${orderId}` );
}


/**
 * Fill Billing details on block checkout page
 *
 * @param {Page}   page            Playwright page object
 * @param {Object} customerDetails Customer billing details
 */
export async function blockFillBillingDetails(page, customerDetails) {
	const card = await page.locator('.wc-block-components-address-card');
	if (await card.isVisible()) {
		await card.locator('.wc-block-components-address-card__edit').click();
	}

	await fillBillingCheckoutBlocks(
		page,
		{
			country: customerDetails.country,
			firstName: customerDetails.firstname,
			lastName: customerDetails.lastname,
			address: customerDetails.addressfirstline,
			zip: customerDetails.postcode,
			city: customerDetails.city,
			state: null,
			isPostalCode: true,
		}
	);

	await page.getByLabel( 'Add a note to your order' ).check();
	await page
		.getByPlaceholder(
			'Notes about your order.'
		)
		.fill( 'This is to avoid flakiness' );

	await page.waitForLoadState('networkidle');
}

/**
 * Fill billing details on checkout page
 *
 * @param {Page}    page                   Playwright page object
 * @param {Object}  customerBillingDetails Customer billing details
 * @param {boolean} isBlock                Is block checkout
 */
export async function fillBillingDetails(
	page,
	customerBillingDetails,
	isBlock = false
) {
	if (isBlock) {
		return blockFillBillingDetails(page, customerBillingDetails);
	}
	const billingSection = await page.locator( '.woocommerce-billing-fields' );

	// The postcode label and required fields depend on the country, so set it first.
	await billingSection.locator( '#billing_country' ).selectOption( customerBillingDetails.country );
	await billingSection.getByLabel( 'First name' ).fill( customerBillingDetails.firstname );
	await billingSection.getByLabel( 'Last name' ).fill( customerBillingDetails.lastname );
	await billingSection.getByLabel( 'Street address' ).fill( customerBillingDetails.addressfirstline );
	await billingSection.getByLabel( 'Town / City' ).fill( customerBillingDetails.city );
	await billingSection.getByLabel( 'Postcode / ZIP' ).fill( customerBillingDetails.postcode );
	await billingSection.getByLabel( 'Phone' ).fill( customerBillingDetails.phone );
}

/**
 * Logs in a user with the given credentials on the provided page, with retries if login fails.
 * @param {Page} page - The Playwright page object to use for the login process.
 * @param {string} username - The username to use for the login process.
 * @param {string} password - The password to use for the login process.
 * @param {number} [retries=3] - The number of retries for the login process in case of failure.
 * @throws {Error} Will throw an error if login fails after the specified number of retries.
 * @returns {Promise<void>} - A promise that resolves when the login process is complete.
 */
export async function login( page, username, password, retries = 3 ) {
	for ( let i = 1; i <= retries; i++ ) {
		try {
			await page.goto( `/wp-login.php` );
			await page.waitForLoadState( 'networkidle' );

			// Fill and submit the login form.
			await page.fill( 'input[name="log"]', username );
			await page.fill( 'input[name="pwd"]', password );
			await page.click( 'input[value="Log In"]' );
			await page.waitForLoadState( 'networkidle' );

			// Check if we're still on the login page (login failed).
			if ( page.url().includes( 'wp-login.php' ) ) {
				const errorEl = await page.$( '#login_error' );
				if ( errorEl ) {
					const errorText = await errorEl.textContent();
					console.error( `  Login error: ${ errorText }` );
				}
				throw new Error(
					`Still on login page after submit: ${ page.url() }`
				);
			}

			// Login succeeded — we're either on wp-admin (admin) or my-account (customer).
			return;
		} catch ( e ) {
			console.error(
				`User log-in failed, Retrying... ${ i }/${ retries }.`,
				e
			);
		}
	}
	throw new Error(
		`User log-in failed for user ${ username } after ${ retries } attempts.`
	);
}
