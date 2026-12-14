/* Sox SEO panel inside the Elementor editor. */
( function () {
	'use strict';

	const t = window.soxSeoEl || {};
	const api = ( path, data, method ) =>
		window.wp.apiFetch( {
			path: '/sox-seo/v1' + path,
			method: method || ( data ? 'POST' : 'GET' ),
			data,
		} );

	function grade( score ) {
		return score >= 80 ? 'good' : score >= 50 ? 'ok' : 'bad';
	}

	function fieldsOf( panel ) {
		const out = {};
		panel.querySelectorAll( '.sox-seo-el-field' ).forEach( ( input ) => {
			out[ input.dataset.field ] = 'checkbox' === input.type ? input.checked : input.value;
		} );
		return out;
	}

	function showAnalysis( panel, analysis, unsaved ) {
		const badge = panel.querySelector( '.sox-seo-el-badge' );
		const text = panel.querySelector( '.sox-seo-el-score-text' );
		const list = panel.querySelector( '.sox-seo-el-issues' );
		badge.textContent = analysis.score;
		badge.className = 'sox-seo-el-badge ' + grade( analysis.score );
		text.textContent = t.score + ( unsaved ? ' · ' + t.unsaved : '' );
		list.textContent = '';
		analysis.checks
			.filter( ( check ) => 'good' !== check.status )
			.forEach( ( check ) => {
				const item = document.createElement( 'li' );
				item.textContent = check.label;
				list.appendChild( item );
			} );
	}

	function counts( panel ) {
		panel.querySelectorAll( '.sox-seo-el-count' ).forEach( ( span ) => {
			const input = panel.querySelector( '[data-field="' + span.dataset.for + '"]' );
			span.textContent = input ? ( t.chars || '%d' ).replace( '%d', input.value.length ) : '';
		} );
	}

	function status( panel, message, isError ) {
		const box = panel.querySelector( '.sox-seo-el-status' );
		box.textContent = message;
		box.style.color = isError ? '#b91c1c' : '';
	}

	function fail( panel, error ) {
		status( panel, t.error + ' ' + ( ( error && error.message ) || '' ), true );
	}

	async function load( panel ) {
		panel.dataset.loaded = '1';
		try {
			const data = await api( '/fields?post_id=' + panel.dataset.post );
			panel.querySelectorAll( '.sox-seo-el-field' ).forEach( ( input ) => {
				const value = data[ input.dataset.field ];
				if ( 'checkbox' === input.type ) {
					input.checked = !! value;
				} else {
					input.value = value || '';
				}
			} );
			counts( panel );
			showAnalysis( panel, data.analysis, false );
		} catch ( error ) {
			fail( panel, error );
		}
	}

	let timer = null;
	function rescore( panel ) {
		counts( panel );
		clearTimeout( timer );
		timer = setTimeout( async () => {
			const fields = fieldsOf( panel );
			try {
				const analysis = await api( '/analyze', {
					post_id: Number( panel.dataset.post ),
					title: fields.title,
					description: fields.description,
					focus_keyword: fields.focus_keyword,
				} );
				showAnalysis( panel, analysis, true );
			} catch ( error ) {
				// The score is a convenience: typing should never show an error.
			}
		}, 600 );
	}

	// Elementor draws the panel again each time the section opens.
	new MutationObserver( () => {
		document.querySelectorAll( '.sox-seo-el:not([data-loaded])' ).forEach( load );
	} ).observe( document.body, { childList: true, subtree: true } );

	document.addEventListener( 'input', ( event ) => {
		const panel = event.target.closest && event.target.closest( '.sox-seo-el' );
		if ( panel && event.target.classList.contains( 'sox-seo-el-field' ) ) {
			rescore( panel );
		}
	} );

	// Keep Elementor's keyboard shortcuts (undo, delete) out of these fields.
	[ 'keydown', 'keyup' ].forEach( ( type ) =>
		document.addEventListener(
			type,
			( event ) => {
				if ( event.target.closest && event.target.closest( '.sox-seo-el' ) ) {
					event.stopPropagation();
				}
			},
			true
		)
	);

	document.addEventListener( 'click', async ( event ) => {
		const button = event.target.closest && event.target.closest( '.sox-seo-el-save, .sox-seo-el-generate' );
		if ( ! button ) {
			return;
		}
		event.preventDefault();
		const panel = button.closest( '.sox-seo-el' );
		const postId = Number( panel.dataset.post );
		button.disabled = true;
		try {
			if ( button.classList.contains( 'sox-seo-el-generate' ) ) {
				status( panel, t.writing );
				const meta = await api( '/meta', { post_id: postId } );
				[ 'focus_keyword', 'title', 'description' ].forEach( ( field ) => {
					const input = panel.querySelector( '[data-field="' + field + '"]' );
					if ( input && meta[ field ] ) {
						input.value = meta[ field ];
					}
				} );
				rescore( panel );
				status( panel, t.written );
			} else {
				status( panel, t.saving );
				const data = await api( '/fields', Object.assign( { post_id: postId }, fieldsOf( panel ) ) );
				showAnalysis( panel, data.analysis, false );
				status( panel, t.saved );
			}
		} catch ( error ) {
			fail( panel, error );
		}
		button.disabled = false;
	} );
} )();
