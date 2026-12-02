/**
 * Marks the year in the side list of the timeline that is being read.
 */
( function () {
	const nav = document.querySelector( '.achievement-timeline-years' );
	if ( !nav ) {
		return;
	}
	const links = Array.from( nav.querySelectorAll( 'a' ) );
	const targets = links.map( ( link ) => document.getElementById( link.hash.slice( 1 ) ) );
	let frame = null;

	function update() {
		frame = null;
		const limit = window.innerHeight / 3;
		let current = 0;
		targets.forEach( ( target, i ) => {
			if ( target && target.getBoundingClientRect().top <= limit ) {
				current = i;
			}
		} );
		links.forEach( ( link, i ) => {
			if ( i === current ) {
				link.setAttribute( 'aria-current', 'true' );
			} else {
				link.removeAttribute( 'aria-current' );
			}
		} );
	}

	window.addEventListener( 'scroll', () => {
		if ( frame === null ) {
			frame = requestAnimationFrame( update );
		}
	}, { passive: true } );
	update();
}() );
