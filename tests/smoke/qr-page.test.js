/**
 * QR PromptPay page script: countdown and payment status polling.
 *
 *   node tests/smoke/qr-page.test.js [tests/smoke/.out/qr-page.js]
 *
 * Runs the inline script that templates/qrnone/qrnone-form.php rendered during
 * the PHP smoke tests (run.php saves it to tests/smoke/.out/qr-page.js) with
 * fake timers, a fake fetch() and a fake page, so no browser is needed.
 * tests/smoke/run.sh runs it after the PHP tests when node is installed.
 */

'use strict';

const fs = require( 'fs' );
const path = require( 'path' );
const vm = require( 'vm' );

const file = process.argv[ 2 ] || path.join( __dirname, '.out', 'qr-page.js' );
if ( ! fs.existsSync( file ) ) {
	console.error( `QR page script not found: ${ file } (run the PHP smoke tests first)` );
	process.exit( 1 );
}
const source = fs.readFileSync( file, 'utf8' );

/**
 * Run the page script for `seconds` of simulated time.
 *
 * @param {Object}   opts
 * @param {number}   opts.expiresIn  Seconds until the QR expires.
 * @param {Function} opts.reply      (pollNumber) => JSON body returned by the status check.
 * @param {number}   opts.seconds    Simulated seconds to run.
 * @param {number}   [opts.clickCancelAt] Second at which "Cancel order" is clicked.
 * @param {boolean}  [opts.confirmCancel] Answer to the confirmation dialog (default yes).
 */
async function runPage( { expiresIn, reply, seconds, clickCancelAt = null, confirmCancel = true } ) {
	let now = Date.UTC( 2026, 10, 30, 3, 0, 0 );
	let nextId = 1;
	const timers = new Map();
	const page = { location: null, polls: 0, shown: [], fetchesAfterLeave: 0, confirmed: 0 };
	const listeners = {};
	const elements = {
		showTime: {
			set innerHTML( v ) {
				page.shown.push( v );
			},
		},
		moneyspace_qr_cancel: {
			disabled: false,
			addEventListener( type, fn ) {
				listeners[ type ] = fn;
			},
		},
	};

	const FakeDate = class extends Date {
		constructor( ...args ) {
			super( ...( args.length ? args : [ now ] ) );
		}
		static now() {
			return now;
		}
	};

	const sandbox = {
		Date: FakeDate,
		Math,
		setInterval( fn, ms ) {
			const id = nextId++;
			timers.set( id, { fn, ms, due: now + ms } );
			return id;
		},
		clearInterval( id ) {
			timers.delete( id );
		},
		fetch() {
			if ( null !== page.location ) {
				page.fetchesAfterLeave++;
			}
			page.polls++;
			const body = reply( page.polls );
			return Promise.resolve( { json: () => Promise.resolve( body ) } );
		},
		document: {
			getElementById( id ) {
				return elements[ id ] || null;
			},
		},
		window: {
			set location( v ) {
				page.location = v;
			},
			confirm() {
				page.confirmed++;
				return confirmCancel;
			},
		},
	};

	const script = source.replace( /var expiresAt = \d+;/, `var expiresAt = ${ now + expiresIn * 1000 };` );
	if ( script === source ) {
		throw new Error( 'expiresAt not found in the page script' );
	}
	vm.runInNewContext( script, sandbox );

	const start = now;
	const end = now + seconds * 1000;
	let clicked = false;
	while ( now < end ) {
		now += 100;
		if ( null !== clickCancelAt && ! clicked && now - start >= clickCancelAt * 1000 ) {
			clicked = true;
			listeners.click();
		}
		for ( const [ id, t ] of [ ...timers ] ) {
			if ( timers.has( id ) && t.due <= now ) {
				t.due += t.ms;
				t.fn();
			}
		}
		await new Promise( ( r ) => setImmediate( r ) ); // let fetch() promises settle
	}
	page.timersLeft = timers.size;
	return page;
}

const cancelUrl = /var cancelUrl = ("[^"]*");/.exec( source );
const customerCancelUrl = /var customerCancelUrl = ("[^"]*");/.exec( source );
const CUSTOMER_CANCEL = customerCancelUrl && JSON.parse( customerCancelUrl[ 1 ] );
const receivedUrl = /var receivedUrl = ("[^"]*");/.exec( source );
const CANCEL = cancelUrl && JSON.parse( cancelUrl[ 1 ] );
const RECEIVED = receivedUrl && JSON.parse( receivedUrl[ 1 ] );

let failed = 0;
let passed = 0;
function check( id, label, ok, detail ) {
	if ( ok ) {
		passed++;
		console.log( `  PASS ${ id } ${ label }` );
	} else {
		failed++;
		console.log( `  FAIL ${ id } ${ label }${ detail ? ` -- ${ detail }` : '' }` );
	}
}

( async () => {
	console.log( `\n[QR page script] TZ=${ process.env.TZ || 'system' }` );

	check( 'QP0', 'Script has the cancel and order page URLs', !! CANCEL && !! RECEIVED && !! CUSTOMER_CANCEL && /[?&]by=customer/.test( CUSTOMER_CANCEL ), `cancel=${ CANCEL } received=${ RECEIVED } customer=${ CUSTOMER_CANCEL }` );

	const pending = { status: 'Pending' };

	let p = await runPage( { expiresIn: 600, seconds: 20, reply: ( n ) => ( n < 3 ? pending : { status: 'Cancel' } ) } );
	check( 'QP1', 'MoneySpace says Cancel -> page goes to the cancel route and stops counting and polling', p.location === CANCEL && 0 === p.timersLeft && 0 === p.fetchesAfterLeave, JSON.stringify( p ) );

	p = await runPage( { expiresIn: 600, seconds: 20, reply: ( n ) => ( n < 2 ? pending : { status: 'Pay Success' } ) } );
	check( 'QP2', 'Pay Success -> order page, timers stopped', p.location === RECEIVED && 0 === p.timersLeft, JSON.stringify( p ) );

	p = await runPage( { expiresIn: 600, seconds: 20, reply: () => ( { status: 'Pay Success', process_url: 'https://shop.test/process/payment/1' } ) } );
	check( 'QP3', 'Pay Success with process_url -> process URL', 'https://shop.test/process/payment/1' === p.location, JSON.stringify( p ) );

	p = await runPage( { expiresIn: 600, seconds: 20, reply: () => ( { status: 'Closed', redirect_url: 'https://shop.test/order-received/1' } ) } );
	check( 'QP4', 'Order closed in WooCommerce -> redirect_url, timers stopped', 'https://shop.test/order-received/1' === p.location && 0 === p.timersLeft, JSON.stringify( p ) );

	const interval = Number( ( /var autoCheckIntervalMs = (\d+);/.exec( source ) || [] )[ 1 ] );
	p = await runPage( { expiresIn: 600, seconds: 30, reply: () => pending } );
	check( 'QP5', `Pending -> stays on the page and keeps polling (every ${ interval } ms)`, interval > 0 && null === p.location && p.polls === Math.floor( 30000 / interval ) && 2 === p.timersLeft, JSON.stringify( { location: p.location, polls: p.polls } ) );

	p = await runPage( { expiresIn: 5, seconds: 10, reply: () => pending } );
	check( 'QP6', 'QR expires -> cancel route, timers stopped', p.location === CANCEL && 0 === p.timersLeft, JSON.stringify( { location: p.location, timersLeft: p.timersLeft } ) );

	// 10 min 30 s left: the first tick (1 s later) shows 10 min 29 s, in any time zone.
	p = await runPage( { expiresIn: 630, seconds: 1, reply: () => pending } );
	check( 'QP7', 'Countdown uses the real expiry (to the second, any time zone)', /อีก 10 นาที 29 วินาที/.test( p.shown[ 0 ] || '' ), p.shown[ 0 ] );

	p = await runPage( { expiresIn: 600, seconds: 10, reply: () => ( { error: 'bad' } ) } );
	check( 'QP8', 'Unexpected response -> stays on the page', null === p.location, JSON.stringify( { location: p.location } ) );

	// "Cancel order" button (polling every few seconds keeps running meanwhile).
	p = await runPage( { expiresIn: 600, seconds: 4, clickCancelAt: 1, reply: () => pending } );
	check( 'QP9', 'Cancel order, still unpaid -> customer cancel route, timers stopped', p.location === CUSTOMER_CANCEL && 1 === p.confirmed && 0 === p.timersLeft, JSON.stringify( { location: p.location, timersLeft: p.timersLeft } ) );

	p = await runPage( { expiresIn: 600, seconds: 4, clickCancelAt: 1, reply: () => ( { status: 'Pay Success', process_url: 'https://shop.test/process/payment/1' } ) } );
	check( 'QP10', 'Cancel order, but the QR was just paid -> payment finished instead', 'https://shop.test/process/payment/1' === p.location, JSON.stringify( { location: p.location } ) );

	p = await runPage( { expiresIn: 600, seconds: 4, clickCancelAt: 1, confirmCancel: false, reply: () => pending } );
	check( 'QP11', 'Cancel order, customer answers No -> stays on the page', null === p.location && 1 === p.confirmed && 2 === p.timersLeft, JSON.stringify( { location: p.location, timersLeft: p.timersLeft } ) );

	console.log( `\n${ passed } passed, ${ failed } failed` );
	process.exit( failed ? 1 : 0 );
} )();
