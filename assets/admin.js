( function () {
	'use strict';
	var root = document.getElementById( 'awp-app' );
	if ( ! root ) {
		return;
	}
	var S = null; // État renvoyé par le serveur.
	var tab = 'accueil';
	var url = window.awpConfig.home;
	var notes = [];
	var body;

	/* ----- Outils ----- */

	// Construit un élément. Les textes passent toujours par createTextNode : rien n'est interprété comme du HTML.
	function h( name, props ) {
		var el = document.createElement( name );
		Object.keys( props || {} ).forEach( function ( k ) {
			var v = props[ k ];
			if ( v === null || v === undefined || v === false ) {
				return;
			}
			if ( k === 'on' ) {
				Object.keys( v ).forEach( function ( e ) {
					el.addEventListener( e, v[ e ] );
				} );
			} else if ( k === 'value' || k === 'checked' ) {
				el[ k ] = v;
			} else {
				el.setAttribute( k, v === true ? '' : v );
			}
		} );
		add( el, Array.prototype.slice.call( arguments, 2 ) );
		return el;
	}
	function add( el, kids ) {
		kids.forEach( function ( c ) {
			if ( Array.isArray( c ) ) {
				add( el, c );
			} else if ( c !== null && c !== undefined && c !== false ) {
				el.appendChild( c.nodeType ? c : document.createTextNode( c ) );
			}
		} );
	}
	function api( path, data, method ) {
		return window.wp.apiFetch( { path: '/awp/v1' + path, method: method || 'POST', data: data } );
	}
	function get( path ) {
		return window.wp.apiFetch( { path: '/awp/v1' + path } );
	}
	function why( e ) {
		return ( e && e.message ) || 'Le serveur n\'a pas répondu. Il a peut-être mis trop de temps : recommencez.';
	}
	function num( n, d ) {
		return Number( n ).toLocaleString( 'fr-FR', { maximumFractionDigits: d || 0 } );
	}
	function size( n ) {
		if ( ! n ) {
			return '0 Ko';
		}
		return n < 1048576 ? num( Math.max( 1, n / 1024 ) ) + ' Ko' : num( n / 1048576, 1 ) + ' Mo';
	}
	function date( t ) {
		return new Date( t * 1000 ).toLocaleString( 'fr-FR', { dateStyle: 'short', timeStyle: 'short' } );
	}
	function btn( label, fn, cls ) {
		var b = h( 'button', { type: 'button', class: 'awp-btn ' + ( cls || '' ) }, label );
		b.addEventListener( 'click', function () {
			var before = b.textContent;
			var p = fn( b );
			if ( p && p.then ) {
				b.disabled = true;
				b.textContent = 'En cours…';
				p.catch( function ( e ) {
					note( why( e ), 'bad' );
				} ).then( function () {
					b.disabled = false;
					b.textContent = before;
				} );
			}
		} );
		return b;
	}
	function note( text, kind ) {
		notes = [ { text: text, kind: kind || 'ok' } ];
		showNotes();
	}
	function showNotes() {
		var zone = document.getElementById( 'awp-notes' );
		zone.textContent = '';
		notes.forEach( function ( n ) {
			zone.appendChild( h( 'div', { class: 'awp-msg ' + n.kind }, n.text ) );
		} );
		if ( notes.length ) {
			zone.scrollIntoView( { block: 'nearest' } );
		}
	}
	function card( title, text ) {
		return h( 'section', { class: 'awp-card' }, h( 'h2', {}, title ), text && h( 'p', {}, text ), Array.prototype.slice.call( arguments, 2 ) );
	}
	function table( heads, rows ) {
		return h( 'div', { class: 'awp-scroll' }, h( 'table', { class: 'awp-table' },
			h( 'thead', {}, h( 'tr', {}, heads.map( function ( t ) {
				return h( 'th', { class: t.charAt( 0 ) === '#' ? 'num' : null, scope: 'col' }, t.replace( '#', '' ) );
			} ) ) ),
			h( 'tbody', {}, rows.map( function ( r ) {
				return h( 'tr', {}, r.map( function ( c, i ) {
					return h( 'td', { class: ( heads[ i ] || '' ).charAt( 0 ) === '#' ? 'num' : null }, c );
				} ) );
			} ) )
		) );
	}
	function urlBar( actions ) {
		var input = h( 'input', { type: 'url', value: url, 'aria-label': 'Adresse de la page', on: { input: function () {
			url = input.value;
		} } } );
		return h( 'div', { class: 'awp-row' }, input, actions );
	}
	function merge( next ) {
		var errors = next.errors || [];
		Object.assign( S, next );
		notes = errors.map( function ( e ) {
			return { text: e, kind: 'bad' };
		} );
		return errors;
	}
	function saveSettings( values ) {
		return api( '/settings', { values: values } ).then( function ( r ) {
			if ( ! merge( r ).length ) {
				notes = [ { text: 'Réglage appliqué. Vérifiez votre site dans une fenêtre de navigation privée.', kind: 'ok' } ];
			}
			render();
		} );
	}
	var LEVEL = { good: 'Bon', warn: 'À améliorer', bad: 'Prioritaire', info: 'À savoir' };
	var IMPACT = { eleve: [ 'Élevé', 'bad' ], moyen: [ 'Moyen', 'warn' ], faible: [ 'Faible', 'good' ] };

	/* ----- Tableau de bord ----- */

	function applyPreset( level, replace ) {
		return api( '/preset', { level: level, replace: !! replace } ).then( function ( r ) {
			if ( ! merge( r ).length ) {
				notes = [ { text: level === 'aucun' ? 'Toutes les optimisations sont désactivées.' : 'Optimisations appliquées. Vérifiez vos menus, formulaires et carrousels dans une fenêtre de navigation privée.', kind: 'ok' } ];
			}
			render();
		} );
	}

	function action( a ) {
		if ( ! a || ! a.type ) {
			return null;
		}
		if ( a.type === 'link' ) {
			return h( 'a', { class: 'awp-btn', href: a.key }, a.label );
		}
		return btn( a.label, function () {
			if ( a.type === 'tab' ) {
				go( a.key );
				return null;
			}
			if ( a.type === 'elementor' ) {
				return api( '/elementor-fix', { key: a.key } ).then( function ( r ) {
					merge( r );
					markFixed( a );
					notes = [ { text: '« ' + a.name + ' » est corrigé. Vous pouvez l\'annuler en bas de cette page.', kind: 'ok' } ];
					render();
				} );
			}
			var v = {};
			var def = S.schema[ a.key ];
			v[ a.key ] = def.on || true;
			return api( '/settings', { values: v } ).then( function ( r ) {
				if ( ! merge( r ).length ) {
					markFixed( a );
					notes = [ { text: '« ' + a.name + ' » est activé.', kind: 'ok' } ];
				}
				render();
			} );
		} );
	}
	function markFixed( a ) {
		( S.audit ? S.audit.items : [] ).forEach( function ( i ) {
			if ( i.action && i.action.key === a.key && i.action.type === a.type ) {
				i.action = {};
				i.done = true;
			}
		} );
	}

	function accueil() {
		var out = [];
		if ( S.wpo ) {
			out.push( card( 'Remplacer ' + S.wpo.name, 'Deux outils de cache ne doivent pas tourner ensemble. Ce bouton désactive ' + S.wpo.name + ' sans le supprimer, puis active les optimisations prudentes. Vous pourrez le réactiver depuis la page Extensions.',
				h( 'div', { class: 'awp-row' }, btn( 'Remplacer ' + S.wpo.name, function () {
					return window.confirm( 'Désactiver ' + S.wpo.name + ' et activer les optimisations prudentes ?' ) ? applyPreset( 'prudent', true ) : null;
				}, 'main' ) ) ) );
		}
		var a = S.audit;
		var run = btn( a ? 'Relancer l\'analyse' : 'Analyser mon site', function () {
			return api( '/audit' ).then( function ( r ) {
				S.audit = r;
				notes = [];
				return get( '/state' ).then( function ( s ) {
					S.history = s.history;
					render();
				} );
			} );
		}, 'main' );
		if ( ! a ) {
			out.push( card( 'Première analyse', 'L\'analyse lit la page d\'accueil, Elementor, la base de données, les images et le serveur. Elle dure moins d\'une minute et ne modifie rien.', run ) );
		} else {
			var bad = a.items.filter( function ( i ) {
				return i.status === 'bad' && ! i.done;
			} ).length;
			out.push( h( 'section', { class: 'awp-card awp-score' },
				h( 'b', { class: a.score >= 80 ? 'good' : a.score >= 50 ? 'warn' : 'bad' }, String( a.score ), h( 'small', {}, ' / 100' ) ),
				h( 'div', {}, h( 'h2', {}, bad ? bad + ( bad > 1 ? ' points prioritaires' : ' point prioritaire' ) : 'Aucun point prioritaire' ),
					h( 'p', { class: 'awp-foot' }, 'Analyse du ' + date( a.time ) + '. Cette note est propre à l\'outil : la note de Google se mesure dans l\'onglet Avant / après.' ),
					a.error && h( 'p', { class: 'bad' }, a.error ) ),
				run ) );
		}
		out.push( card( 'Optimiser en un clic', 'Commencez par le niveau prudent. Le niveau avancé va plus loin sur le JavaScript et demande de vérifier votre site ensuite. Tout peut être annulé.',
			h( 'div', { class: 'awp-row' },
				btn( 'Appliquer le niveau prudent', function () {
					return applyPreset( 'prudent' );
				}, 'main' ),
				btn( 'Appliquer le niveau avancé', function () {
					return applyPreset( 'avance' );
				} ),
				btn( 'Tout désactiver', function () {
					return applyPreset( 'aucun' );
				} ) ) ) );
		if ( a ) {
			var cats = {};
			a.items.forEach( function ( i ) {
				var key = i.status === 'good' ? 'Déjà en ordre' : 'À faire, par ordre d\'effet attendu';
				( cats[ key ] = cats[ key ] || [] ).push( i );
			} );
			Object.keys( cats ).forEach( function ( key ) {
				out.push( card( key, '', cats[ key ].map( function ( i ) {
					return h( 'div', { class: 'awp-item' },
						h( 'span', { class: 'st ' + ( i.done ? 'good' : i.status ) }, i.done ? 'Corrigé' : LEVEL[ i.status ] ),
						h( 'div', {}, h( 'strong', {}, i.label + ' : ' + i.value ), h( 'span', { class: 'info' }, '  ' + i.cat ), h( 'p', {}, i.why ) ),
						h( 'div', {}, i.status === 'good' ? null : action( i.action ) ) );
				} ) ) );
			} );
		}
		if ( S.journal.length ) {
			out.push( card( 'Réglages Elementor modifiés', 'Chaque changement garde l\'ancienne valeur.', table( [ 'Réglage', 'Date', '' ], S.journal.map( function ( j ) {
				return [ j.label, date( j.time ), btn( 'Annuler', function () {
					return api( '/undo', { id: j.id } ).then( function ( r ) {
						merge( r );
						notes = [ { text: 'Réglage rétabli.', kind: 'ok' } ];
						render();
					} );
				} ) ];
			} ) ) ) );
		}
		return out;
	}

	/* ----- Extensions ----- */

	function plugins() {
		var p = S.profile;
		var out = [ card( 'Quelle extension ralentit le site ?', 'La page est chargée plusieurs fois avec un chronomètre autour de chaque extension. Vos visiteurs ne sont pas concernés. Mesurez aussi une page intérieure : les extensions n\'agissent pas partout de la même façon.',
			urlBar( btn( 'Mesurer les extensions', function () {
				return api( '/profile', { url: url } ).then( function ( r ) {
					S.profile = r;
					notes = [];
					render();
				} );
			}, 'main' ) ) ) ];
		if ( ! p ) {
			return out;
		}
		out.push( card( 'Classement', 'Page ' + p.url + ', mesurée le ' + date( p.time ) + '. ' + num( p.total ) + ' ms de calcul, ' + p.queries + ' requêtes à la base, ' + size( p.memory ) + ' de mémoire.' + ( p.cached ? ' Le cache de pages évite ce calcul à la plupart des visiteurs. Les fichiers chargés chez le visiteur, eux, comptent toujours.' : '' ),
			table( [ 'Extension', 'Effet', '#Temps serveur', '#Part', '#Requêtes', '#Services externes', '#Mémoire', '#CSS et JS', '' ], p.rows.map( function ( r ) {
				var cell = h( 'div', {} );
				var name = S.plugins[ r.owner ];
				if ( r.file && name && name.active ) {
					cell.appendChild( btn( 'Tester sans', function () {
						return api( '/without', { url: p.url, plugin: r.file } ).then( function ( t ) {
							cell.textContent = '';
							if ( ! t.works ) {
								cell.appendChild( h( 'span', { class: 'sub' }, 'La page ne fonctionne pas sans cette extension.' ) );
								return;
							}
							var d = t.with - t.without;
							var k = t.gz_with - t.gz_without;
							cell.appendChild( h( 'span', { class: 'sub' }, 'Sans elle : ' + num( t.without ) + ' ms au lieu de ' + num( t.with ) + ' ms' + ( Math.abs( d ) < Math.max( 15, t.with * 0.05 ) ? ' (écart non significatif)' : '' ) + ', ' + ( k > 0 ? size( k ) + ' de CSS et JS en moins' : 'même poids de CSS et JS' ) + '.' ) );
						} );
					} ) );
				}
				return [
					h( 'div', {}, h( 'strong', {}, r.name ), r.advice && h( 'span', { class: 'sub' }, r.advice ) ),
					h( 'strong', { class: IMPACT[ r.level ][ 1 ] }, IMPACT[ r.level ][ 0 ] ),
					num( r.ms ) + ' ms', r.share + ' %', String( r.queries ), r.http ? num( r.http_ms ) + ' ms' : '–', size( r.mem ), r.files ? size( r.gz ) + ' / ' + r.files + ( r.files > 1 ? ' fichiers' : ' fichier' ) : '–', cell
				];
			} ) ),
			h( 'p', { class: 'awp-foot' }, '« Tester sans » charge la page en ignorant l\'extension, pour cette seule mesure. L\'extension reste active et rien n\'est écrit en base. Si une extension est inutile, désactivez-la depuis la page Extensions.' ),
			h( 'p', { class: 'awp-foot' }, 'La mémoire est celle prise au démarrage de l\'extension. CSS et JS : poids compressé des fichiers hébergés chez vous.' ) ) );
		if ( p.widgets.length ) {
			out.push( card( 'Widgets Elementor les plus lents', 'Temps de fabrication de chaque widget sur cette page, sans le cache des éléments d\'Elementor. Quand ce cache est actif, il évite la plus grande partie de ce travail.',
				table( [ 'Widget', 'Extension', '#Nombre', '#Temps total' ], p.widgets.map( function ( w ) {
					return [ w.title || w.name, w.plugin, String( w.count ), num( w.ms, 1 ) + ' ms' ];
				} ) ) ) );
		}
		return out;
	}

	/* ----- Page ----- */

	function page() {
		var out = [ card( 'Analyser une page', 'Détaille ce que charge une page et permet de retirer les fichiers inutiles.', urlBar( btn( 'Analyser', function () {
			return api( '/analyze', { url: url } ).then( function ( r ) {
				S.page = r;
				notes = [];
				render();
			} );
		}, 'main' ) ) ) ];
		var p = S.page;
		if ( p ) {
			out.push( card( 'Résumé', p.url, table( [ 'Mesure', '#Valeur' ], [
				[ 'Réponse du serveur', num( p.ttfb ) + ' ms' ],
				[ 'Page servie par un cache', p.cache_hit ? 'oui' : 'non' ],
				[ 'Éléments HTML', num( p.dom ) + ' (profondeur ' + p.depth + ')' ],
				[ 'CSS', p.css.count + ' fichiers, ' + size( p.css.gz ) ],
				[ 'JavaScript', p.js.count + ' fichiers, ' + size( p.js.gz ) ],
				[ 'Fichiers qui bloquent l\'affichage', String( p.css.blocking + p.js.blocking ) ],
				[ 'Images', p.images.count + ', ' + size( p.images.weight ) ],
				[ 'Images sans dimensions', String( p.images.no_size ) ],
				[ 'Services externes', p.hosts.join( ', ' ) || 'aucun' ]
			] ) ) );
			var sorted = p.assets.slice().sort( function ( a, b ) {
				return b.gz - a.gz;
			} );
			out.push( card( 'Fichiers CSS et JavaScript', 'Si une extension charge ses fichiers sur une page où elle ne sert pas, retirez-les. Vérifiez la page juste après. Un fichier nécessaire à un autre reste chargé.',
				table( [ 'Fichier', 'Origine', '#Poids', 'Bloque', '' ], sorted.map( function ( a ) {
					var info = S.plugins[ a.owner ];
					return [ h( 'span', { class: 'path' }, a.file || a.url ), info ? info.name : a.external || ( a.owner === 'core' ? 'WordPress' : a.owner.replace( 'theme:', 'Thème ' ).replace( 'plugin:', '' ) ), a.external ? 'externe' : size( a.gz ), a.blocking ? 'oui' : 'non',
						a.handle ? h( 'div', { class: 'awp-row' }, p.post_id ? btn( 'Retirer ici', function () {
							return unload( a, 'page', p.post_id );
						} ) : null, btn( 'Retirer partout', function () {
							return window.confirm( 'Ne plus charger ' + a.file + ' sur tout le site ?' ) ? unload( a, 'all', 0 ) : null;
						} ) ) : '' ];
				} ) ) ) );
			if ( p.images.list.length ) {
				out.push( card( 'Images les plus lourdes de la page', '', table( [ 'Image', '#Poids' ], p.images.list.map( function ( i ) {
					return [ i.file, size( i.size ) ];
				} ) ) ) );
			}
		}
		if ( S.unload.length ) {
			out.push( card( 'Fichiers retirés', '', table( [ 'Fichier', 'Où', '' ], S.unload.map( function ( u ) {
				return [ u.handle + ' (' + u.type + ')', u.scope === 'all' ? 'tout le site' : 'page n° ' + u.page, btn( 'Remettre', function () {
					return api( '/unload', Object.assign( { remove: true }, u ) ).then( function ( r ) {
						merge( r );
						render();
					} );
				} ) ];
			} ) ) ) );
		}
		return out;
	}
	function unload( a, scope, id ) {
		return api( '/unload', { type: a.type, handle: a.handle, scope: scope, page: id } ).then( function ( r ) {
			merge( r );
			notes = [ { text: a.file + ' n\'est plus chargé. Vérifiez la page. Pour revenir en arrière, utilisez « Remettre » plus bas.', kind: 'ok' } ];
			render();
		} );
	}

	/* ----- Avant / après ----- */

	var LABELS = { ttfb: [ 'Réponse du serveur', 'ms' ], requests: [ 'Fichiers demandés', '' ], blocking: [ 'Fichiers qui bloquent l\'affichage', '' ], css: [ 'CSS', 'o' ], js: [ 'JavaScript', 'o' ], images: [ 'Images', 'o' ], weight: [ 'Poids total', 'o' ], dom: [ 'Éléments HTML', '' ] };
	function val( v, unit ) {
		return unit === 'o' ? size( v ) : num( v ) + ( unit ? ' ' + unit : '' );
	}
	function compare() {
		var out = [ card( 'Comparer avec et sans optimisation', 'La même page est chargée des deux façons, l\'une après l\'autre. Les fichiers externes ne sont pas comptés dans le poids.', urlBar( btn( 'Comparer', function () {
			return api( '/compare', { url: url } ).then( function ( r ) {
				S.compare = r;
				notes = [];
				return get( '/state' ).then( function ( s ) {
					S.history = s.history;
					render();
				} );
			} );
		}, 'main' ) ) ) ];
		if ( S.compare ) {
			var c = S.compare;
			out.push( card( 'Résultat', c.url, table( [ 'Mesure', '#Sans', '#Avec', '#Écart' ], Object.keys( LABELS ).map( function ( k ) {
				var b = c.before[ k ], a = c.after[ k ], d = b ? Math.round( 100 * ( a - b ) / b ) : 0;
				return [ LABELS[ k ][ 0 ], val( b, LABELS[ k ][ 1 ] ), val( a, LABELS[ k ][ 1 ] ), h( 'strong', { class: d < -2 ? 'good' : d > 2 ? 'bad' : 'info' }, ( d > 0 ? '+' : '' ) + d + ' %' ) ];
			} ) ) ) );
		}
		var off = h( 'input', { type: 'checkbox', id: 'awp-off' } );
		var dev = h( 'select', { 'aria-label': 'Appareil' }, h( 'option', { value: 'mobile' }, 'Mobile' ), h( 'option', { value: 'desktop' }, 'Ordinateur' ) );
		out.push( card( 'Mesurer avec Google PageSpeed', 'La référence pour juger du résultat. L\'adresse de la page est envoyée à Google : le site doit être en ligne et public. La mesure prend environ 30 secondes et varie de quelques points d\'un essai à l\'autre.',
			urlBar( [ dev, btn( 'Mesurer', function () {
				return google( dev.value, off.checked );
			}, 'main' ) ] ),
			h( 'p', { class: 'awp-foot' }, off, h( 'label', { for: 'awp-off' }, ' Mesurer sans les optimisations, pour comparer' ) ),
			S.google && h( 'div', {}, h( 'h3', {}, 'Score : ' + S.google.score + ' / 100' ), table( [ 'Mesure', '#Valeur' ], S.google.rows ), S.google.tips.length ? h( 'h3', {}, 'Pistes signalées par Google' ) : null, S.google.tips.length ? table( [ 'Piste', '#Gain possible' ], S.google.tips ) : null ) ) );
		var hist = S.history.filter( function ( x ) {
			return x.values;
		} );
		if ( hist.length ) {
			out.push( card( 'Historique', '', table( [ 'Date', 'Type', 'Page', '#Note', '#Serveur', '#Poids', '#Affichage principal' ], hist.map( function ( x ) {
				var v = x.values;
				return [ date( x.time ), { audit: 'Analyse', comparaison: 'Comparaison', google: 'Google ' + ( v.device || '' ) + ( v.off ? ', sans optimisation' : '' ) }[ x.kind ] || x.kind, h( 'span', { class: 'path' }, x.url ), v.score !== undefined ? String( v.score ) : '–', v.ttfb !== undefined ? num( v.ttfb ) + ' ms' : '–', v.weight ? size( v.weight ) : '–', v.lcp ? num( v.lcp / 1000, 1 ) + ' s' : '–' ];
			} ) ) ) );
		}
		return out;
	}
	function google( device, off ) {
		var target = off ? url + ( url.indexOf( '?' ) < 0 ? '?' : '&' ) + 'awp_off=1' : url;
		var q = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed?category=performance&locale=fr&strategy=' + device + '&url=' + encodeURIComponent( target ) + ( S.values.psi_key ? '&key=' + encodeURIComponent( S.values.psi_key ) : '' );
		return window.fetch( q ).then( function ( r ) {
			return r.json().then( function ( j ) {
				if ( ! r.ok ) {
					if ( r.status === 429 || r.status === 403 ) {
						throw new Error( 'Google a refusé la demande (quota ou clé). Créez une clé gratuite sur console.cloud.google.com, activez « PageSpeed Insights API », puis collez-la dans Réglages, rubrique Mesures.' );
					}
					throw new Error( 'Google n\'a pas pu mesurer la page : ' + ( ( j.error && j.error.message ) || r.status ) );
				}
				var lh = j.lighthouseResult, a = lh.audits, m = function ( id ) {
					return a[ id ] ? a[ id ].numericValue : null;
				};
				var values = { score: Math.round( 100 * lh.categories.performance.score ), lcp: m( 'largest-contentful-paint' ), tbt: m( 'total-blocking-time' ), cls: m( 'cumulative-layout-shift' ), fcp: m( 'first-contentful-paint' ), si: m( 'speed-index' ) };
				S.google = {
					score: values.score,
					rows: [ [ 'Affichage principal (LCP)', num( values.lcp / 1000, 1 ) + ' s' ], [ 'Premier affichage (FCP)', num( values.fcp / 1000, 1 ) + ' s' ], [ 'Blocage par le JavaScript (TBT)', num( values.tbt ) + ' ms' ], [ 'Stabilité (CLS)', num( values.cls, 3 ) ], [ 'Vitesse perçue (Speed Index)', num( values.si / 1000, 1 ) + ' s' ] ],
					tips: Object.keys( a ).map( function ( id ) {
						var s = a[ id ].metricSavings || {};
						return { t: a[ id ].title, g: Math.max( s.LCP || 0, s.FCP || 0, s.TBT || 0, s.INP || 0 ), s: a[ id ].score };
					} ).filter( function ( t ) {
						return t.g >= 50 && t.s !== 1;
					} ).sort( function ( x, y ) {
						return y.g - x.g;
					} ).slice( 0, 8 ).map( function ( t ) {
						return [ t.t, num( t.g ) + ' ms' ];
					} )
				};
				return api( '/history', { url: url, device: device, off: off, values: values } );
			} );
		} ).then( function ( list ) {
			S.history = list;
			notes = [];
			render();
		} );
	}

	/* ----- Elementor ----- */

	function elementor() {
		var d = S.elementor;
		if ( ! d ) {
			return load( '/elementor', 'elementor' );
		}
		if ( ! d.active ) {
			return [ card( 'Elementor n\'est pas actif', 'Activez Elementor pour voir cet onglet.' ) ];
		}
		return [
			card( 'Réglages de performance', 'Elementor ' + d.version + '.', Object.keys( d.settings ).map( function ( k ) {
				var s = d.settings[ k ];
				return h( 'div', { class: 'awp-item' }, h( 'span', { class: 'st ' + ( s.ok ? 'good' : 'warn' ) }, s.ok ? 'Actif' : 'Inactif' ), h( 'div', {}, h( 'strong', {}, s.label ), ! s.safe && h( 'span', { class: 'awp-tag' }, 'à vérifier ensuite' ), h( 'p', {}, s.why ) ),
					h( 'div', {}, s.ok ? null : btn( 'Corriger', function () {
						return api( '/elementor-fix', { key: k } ).then( function ( r ) {
							merge( r );
							S.elementor = null;
							notes = [ { text: '« ' + s.label + ' » est corrigé. L\'annulation se trouve en bas du tableau de bord.', kind: 'ok' } ];
							render();
						} );
					} ) ) );
			} ) ),
			card( 'Pages les plus chargées', 'Moins une page contient d\'éléments, plus elle réagit vite. « Anciennes sections » : converties en conteneurs, elles produisent moins de HTML.',
				d.pages.length ? table( [ 'Page', '#Éléments', '#Profondeur', '#Anciennes sections', '#Animations', '#Carrousels', '#Vidéos non différées', '#Fonds vidéo', '' ], d.pages.map( function ( p ) {
					return [ h( 'div', {}, h( 'a', { href: p.url, target: '_blank', rel: 'noopener' }, p.title || '(sans titre)' ), h( 'span', { class: 'sub' }, Object.keys( p.widgets ).map( function ( w ) {
						return w + ' × ' + p.widgets[ w ];
					} ).join( ', ' ) ) ), h( 'span', { class: p.elements > 250 ? 'bad' : p.elements > 120 ? 'warn' : '' }, String( p.elements ) ), String( p.depth ), String( p.sections ), String( p.animations ), String( p.sliders ), String( p.videos ), String( p.bg_videos ), h( 'a', { class: 'awp-btn', href: p.edit }, 'Modifier' ) ];
				} ) ) : 'Aucune page publiée avec Elementor.' )
		];
	}

	/* ----- Images ----- */

	function loop( path, first, progress ) {
		return api( path, first ).then( function step( r ) {
			return progress( r ) ? api( path, {} ).then( step ) : r;
		} );
	}
	function images() {
		var d = S.images;
		if ( ! d ) {
			return load( '/images', 'images' );
		}
		var bar = h( 'i', { style: 'width:' + ( d.total ? 100 * d.converted / d.total : 0 ) + '%' } );
		var text = h( 'p', {}, d.converted + ' images converties sur ' + d.total + ', ' + size( d.saved ) + ' gagnés.' );
		var out = [ card( 'Conversion en WebP', d.supported ? 'Les originaux sont conservés. Les versions WebP prennent un peu de place en plus sur le serveur. Gardez cette page ouverte pendant la conversion.' : 'Votre serveur ne sait pas créer d\'images WebP. Demandez à votre hébergeur d\'activer le WebP dans GD ou Imagick.',
			text, h( 'div', { class: 'awp-bar' }, bar ),
			d.supported && h( 'div', { class: 'awp-row' }, btn( 'Convertir les images', function () {
				return loop( '/webp', {}, function ( r ) {
					var done = d.total - r.left;
					bar.style.width = ( d.total ? 100 * done / d.total : 100 ) + '%';
					text.textContent = done + ' images traitées sur ' + d.total + '.';
					return ! r.finished;
				} ).then( function () {
					S.images = null;
					notes = [ { text: S.values.webp_serve ? 'Conversion terminée.' : 'Conversion terminée. Activez « Servir les images en WebP » dans les réglages pour en profiter.', kind: 'ok' } ];
					render();
				} );
			}, 'main' ), ! S.values.webp_serve && btn( 'Servir les images en WebP', function () {
				return saveSettings( { webp_serve: true } );
			} ), d.errors.length ? btn( 'Retenter les échecs', function () {
				return api( '/webp', { reset: 'errors' } ).then( function () {
					S.images = null;
					render();
				} );
			} ) : null, d.converted ? btn( 'Supprimer les versions WebP', function () {
				return window.confirm( 'Supprimer toutes les versions WebP ? Les originaux restent.' ) ? api( '/webp', { reset: 'all' } ).then( function () {
					S.images = null;
					render();
				} ) : null;
			} ) : null ),
			d.errors.length ? table( [ 'Image en échec', 'Motif' ], d.errors.map( function ( e ) {
				return [ h( 'a', { href: e.edit }, e.title ), e.error ];
			} ) ) : null ) ];
		if ( d.heavy.length ) {
			out.push( card( 'Images les plus lourdes', 'Une image affichée en pleine largeur dépasse rarement 2000 pixels. Remplacez celles qui sont bien plus grandes que nécessaire.', table( [ 'Image', '#Dimensions', '#Original', '#WebP' ], d.heavy.map( function ( i ) {
				return [ h( 'a', { href: i.edit }, i.title ), i.width + ' × ' + i.height, size( i.size ), i.webp ? size( i.webp ) : '–' ];
			} ) ) ) );
		}
		var u = d.unused;
		var prog = h( 'i', { style: 'width:' + u.progress + '%' } );
		var picked = {};
		out.push( card( 'Images inutilisées', 'Recherche dans toutes les tables du site, y compris celles des autres extensions. Une image citée seulement dans un fichier du thème ou sur un autre site peut être signalée à tort : c\'est pourquoi elles passent d\'abord en quarantaine.',
			h( 'div', { class: 'awp-bar' }, prog ),
			h( 'div', { class: 'awp-row' }, btn( u.finished ? 'Relancer la recherche' : 'Rechercher', function () {
				return loop( '/unused', { 'do': 'start' }, function ( r ) {
					prog.style.width = r.progress + '%';
					d.unused = r;
					return ! r.finished;
				} ).then( function () {
					notes = [];
					render();
				} );
			}, 'main' ), u.items.length ? btn( 'Mettre la sélection en quarantaine', function () {
				var ids = Object.keys( picked ).filter( function ( k ) {
					return picked[ k ];
				} );
				if ( ! ids.length ) {
					note( 'Cochez d\'abord des images.', 'bad' );
					return null;
				}
				return unused( 'quarantine', ids, ids.length + ( ids.length > 1 ? ' images déplacées' : ' image déplacée' ) + '. Parcourez votre site, puis supprimez-les définitivement si tout va bien.' );
			} ) : null ),
			u.finished ? h( 'p', { class: 'awp-foot' }, u.count ? u.count + ' images sans utilisation trouvée, ' + size( u.size ) + '. Les 60 plus lourdes sont listées.' : 'Aucune image inutilisée trouvée le ' + date( u.finished ) + '.' ) : null,
			u.items.length ? table( [ '', '', 'Image', 'Ajoutée le', '#Poids' ], u.items.map( function ( i ) {
				return [ h( 'input', { type: 'checkbox', 'aria-label': 'Choisir ' + i.title, on: { change: function ( e ) {
					picked[ i.id ] = e.target.checked;
				} } } ), i.thumb ? h( 'img', { src: i.thumb, alt: '', loading: 'lazy' } ) : '', h( 'a', { href: i.edit }, i.title ), i.date, size( i.size ) ];
			} ) ) : null ) );
		if ( u.quarantine.length ) {
			var ids = u.quarantine.map( function ( q ) {
				return q.id;
			} );
			out.push( card( 'Quarantaine', 'Ces images ne sont plus visibles sur le site, mais rien n\'est supprimé.', h( 'div', { class: 'awp-row' }, btn( 'Tout rétablir', function () {
				return unused( 'restore', ids, 'Images rétablies.' );
			} ), btn( 'Tout supprimer définitivement', function () {
				return window.confirm( 'Supprimer définitivement ' + ids.length + ' images ? Cette action ne peut pas être annulée.' ) ? unused( 'delete', ids, 'Images supprimées.' ) : null;
			}, 'danger' ) ), table( [ 'Image', 'Depuis le', '#Poids', '' ], u.quarantine.map( function ( q ) {
				return [ q.title, date( q.time ), size( q.size ), btn( 'Rétablir', function () {
					return unused( 'restore', [ q.id ], 'Image rétablie.' );
				} ) ];
			} ) ) ) );
		}
		return out;
	}
	function unused( what, ids, text ) {
		return api( '/unused', { 'do': what, ids: ids } ).then( function ( r ) {
			S.images.unused = r;
			notes = [ { text: text, kind: 'ok' } ];
			render();
		} );
	}

	/* ----- Base de données ----- */

	function database() {
		var d = S.database;
		if ( ! d ) {
			return load( '/database', 'database' );
		}
		function reload( r ) {
			S.database = r && r.tables ? r : null;
			render();
		}
		function clean( key ) {
			return loop( '/clean', { task: key }, function () {
				return false;
			} ).then( function again( r ) {
				return r.left > 0 && r.deleted > 0 ? api( '/clean', { task: key } ).then( again ) : r;
			} );
		}
		var todo = d.tasks.filter( function ( t ) {
			return t.count;
		} );
		return [
			card( 'Nettoyage', 'Faites une sauvegarde avant le premier nettoyage : les éléments supprimés ne peuvent pas être récupérés. Taille totale de la base : ' + size( d.size ) + '.',
				table( [ 'Élément', '#Nombre', '' ], d.tasks.map( function ( t ) {
					return [ h( 'div', {}, h( 'strong', {}, t.label ), h( 'span', { class: 'sub' }, t.help ) ), num( t.count ), t.count ? btn( 'Nettoyer', function () {
						return window.confirm( 'Supprimer ' + num( t.count ) + ' éléments (' + t.label + ') ? Cette action ne peut pas être annulée.' ) ? clean( t.key ).then( function () {
							notes = [ { text: t.label + ' : nettoyage terminé.', kind: 'ok' } ];
							reload();
						} ) : null;
					} ) : '' ];
				} ) ),
				h( 'p', { class: 'awp-foot' }, todo.length ? btn( 'Tout nettoyer', function () {
					return window.confirm( 'Nettoyer les ' + todo.length + ' catégories ? Cette action ne peut pas être annulée.' ) ? todo.reduce( function ( p, t ) {
						return p.then( function () {
							return clean( t.key );
						} );
					}, Promise.resolve() ).then( function () {
						notes = [ { text: 'Nettoyage terminé.', kind: 'ok' } ];
						reload();
					} ) : null;
				}, 'main' ) : 'Rien à nettoyer.' ),
				h( 'p', { class: 'awp-foot' }, d.next ? 'Prochain nettoyage planifié : ' + date( d.next ) + '.' : 'Aucun nettoyage planifié. La planification se trouve dans Réglages.' ) ),
			card( 'Options lues à chaque page', d.autoload.count + ' options, ' + size( d.autoload.size ) + '. Pour une grosse option rarement utile, retirez la lecture automatique : rien n\'est supprimé, WordPress la lira seulement quand une extension la demandera.',
				table( [ 'Option', '#Poids', 'À chaque page', '' ], d.options.map( function ( o ) {
					return [ h( 'span', { class: 'path' }, o.name ), size( o.size ), o.on ? 'oui' : 'non', o.protected ? 'nécessaire' : btn( o.on ? 'Retirer' : 'Remettre', function () {
						return api( '/autoload', { name: o.name, on: ! o.on } ).then( reload );
					} ) ];
				} ) ) ),
			card( 'Tables', 'Optimiser une table récupère la place laissée par les suppressions. Le nombre de lignes est une estimation.', table( [ 'Table', 'Origine', '#Lignes', '#Poids', '#Place récupérable', 'Format', '' ], d.tables.map( function ( t ) {
				return [ h( 'span', { class: 'path' }, t.name ), t.core ? 'WordPress' : 'extension', num( t.rows ), size( t.size ), size( t.free ), t.engine, h( 'div', { class: 'awp-row' }, btn( 'Optimiser', function () {
					return api( '/table', { name: t.name, action: 'optimize' } ).then( function ( r ) {
						notes = [ { text: t.name + ' est optimisée.', kind: 'ok' } ];
						reload( r );
					} );
				} ), t.engine.toLowerCase() === 'myisam' ? btn( 'Passer en InnoDB', function () {
					return window.confirm( 'Convertir ' + t.name + ' en InnoDB ? Faites une sauvegarde avant.' ) ? api( '/table', { name: t.name, action: 'innodb' } ).then( reload ) : null;
				} ) : null ) ];
			} ) ) )
		];
	}

	/* ----- Visiteurs ----- */

	function visitors() {
		var d = S.visitors;
		if ( ! d ) {
			return load( '/visitors', 'visitors' );
		}
		var M = { LCP: 'Affichage principal (LCP)', INP: 'Réactivité (INP)', CLS: 'Stabilité (CLS)', TTFB: 'Réponse du serveur (TTFB)' };
		var G = { LCP: '2,5 s', INP: '200 ms', CLS: '0,1', TTFB: '800 ms' };
		function cell( k, x ) {
			if ( x.value === null ) {
				return '–';
			}
			return h( 'strong', { class: x.rate }, k === 'CLS' ? num( x.value, 2 ) : k === 'INP' ? num( x.value ) + ' ms' : num( x.value / 1000, 1 ) + ' s' );
		}
		var out = [ card( 'Vitesse chez vos visiteurs', 'Valeur que 75 % des visites ne dépassent pas, sur 28 jours. C\'est la méthode de Google. Aucun cookie ni donnée personnelle n\'est enregistré.', d.enabled ? btn( 'Actualiser', function () {
			S.visitors = null;
			render();
		} ) : btn( 'Activer la mesure', function () {
			return saveSettings( { rum: true } ).then( function () {
				S.visitors = null;
				render();
			} );
		}, 'main' ) ) ];
		if ( ! Object.keys( d.all ).length ) {
			out.push( card( 'Pas encore de données', d.enabled ? 'Les premières mesures arrivent dès que des visiteurs quittent une page. Vos propres visites ne comptent pas quand vous êtes connecté.' : 'Activez la mesure pour commencer.' ) );
			return out;
		}
		out.push( card( 'Ensemble du site', '', table( [ 'Mesure', '#Objectif', '#Mobile', '#Ordinateur', '#Visites mesurées' ], Object.keys( M ).map( function ( k ) {
			var none = { value: null, n: 0 }, m = ( d.all.m || {} )[ k ] || none, o = ( d.all.d || {} )[ k ] || none;
			return [ M[ k ], G[ k ], cell( k, m ), cell( k, o ), num( m.n + o.n ) ];
		} ) ) ) );
		function list( title, first, rows, key ) {
			return card( title, '', table( [ first, '#LCP', '#INP', '#CLS', '#TTFB', '#Visites' ], rows.map( function ( r ) {
				return [ h( 'span', { class: 'path' }, key === 'day' ? new Date( r.day + 'T12:00:00' ).toLocaleDateString( 'fr-FR' ) : r.path ), cell( 'LCP', r.LCP ), cell( 'INP', r.INP ), cell( 'CLS', r.CLS ), cell( 'TTFB', r.TTFB ), num( Math.max( r.LCP.n, r.TTFB.n ) ) ];
			} ) ) );
		}
		out.push( list( 'Par page', 'Page', d.pages, 'path' ) );
		out.push( list( 'Par jour', 'Jour', d.daily.slice().reverse(), 'day' ) );
		return out;
	}

	/* ----- Réglages ----- */

	var GROUPS = { cache: 'Cache et navigation', code: 'CSS et JavaScript', media: 'Images et vidéos', wp: 'Allègements de WordPress', db: 'Base de données', mesure: 'Mesures', cloudflare: 'Cloudflare' };
	function reglages() {
		var draft = {};
		var out = Object.keys( GROUPS ).map( function ( g ) {
			return card( GROUPS[ g ], g === 'cache' ? S.cache.pages + ' pages en cache, ' + size( S.cache.size ) + '.' : '', Object.keys( S.schema ).filter( function ( k ) {
				return S.schema[ k ].group === g;
			} ).map( function ( k ) {
				var d = S.schema[ k ], v = S.values[ k ], id = 'awp-' + k, field;
				var set = function ( e ) {
					draft[ k ] = d.type === 'bool' ? e.target.checked : e.target.value;
				};
				if ( d.type === 'bool' ) {
					field = h( 'input', { type: 'checkbox', id: id, checked: !! v, on: { change: set } } );
				} else if ( d.type === 'select' ) {
					field = h( 'select', { id: id, on: { change: set } }, Object.keys( d.options ).map( function ( o ) {
						return h( 'option', { value: o, selected: o === v }, d.options[ o ] );
					} ) );
				} else if ( d.type === 'multi' ) {
					field = h( 'div', { id: id, role: 'group', 'aria-label': d.label }, Object.keys( d.options ).map( function ( o ) {
						return h( 'div', {}, h( 'input', { type: 'checkbox', id: id + o, value: o, checked: v.indexOf( o ) >= 0, on: { change: function () {
							draft[ k ] = Array.prototype.map.call( field.querySelectorAll( 'input:checked' ), function ( x ) {
								return x.value;
							} );
						} } } ), ' ', h( 'label', { for: id + o, style: 'font-weight:400' }, d.options[ o ] ) );
					} ) );
				} else if ( d.type === 'text' ) {
					field = h( 'textarea', { id: id, value: v, on: { input: set } } );
				} else {
					field = h( 'input', { type: d.type === 'int' ? 'number' : d.type === 'secret' ? 'password' : 'text', autocomplete: 'off', min: d.min, max: d.max, id: id, value: String( v ), on: { input: set } } );
				}
				return h( 'div', { class: 'awp-set' }, h( 'div', {}, h( 'label', { for: id }, d.label ), d.level === 'avance' && h( 'span', { class: 'awp-tag' }, 'à vérifier ensuite' ), d.help && h( 'p', {}, d.help ) ), h( 'div', {}, field ) );
			} ) );
		} );
		out.push( h( 'div', { class: 'awp-save' }, btn( 'Enregistrer', function () {
			return saveSettings( draft );
		}, 'main' ), h( 'span', { class: 'info' }, 'Un souci d\'affichage ? Ajoutez ?awp_off=1 à l\'adresse d\'une page pour la voir sans optimisation.' ) ) );
		return out;
	}

	/* ----- Ossature ----- */

	var TABS = [ [ 'accueil', 'Tableau de bord', accueil ], [ 'plugins', 'Extensions', plugins ], [ 'page', 'Page', page ], [ 'compare', 'Avant / après', compare ], [ 'elementor', 'Elementor', elementor ], [ 'images', 'Images', images ], [ 'database', 'Base de données', database ], [ 'visitors', 'Visiteurs', visitors ], [ 'reglages', 'Réglages', reglages ] ];

	function load( path, key ) {
		get( path ).then( function ( r ) {
			S[ key ] = r;
			if ( tab === key ) {
				render();
			}
		} ).catch( function ( e ) {
			note( why( e ), 'bad' );
		} );
		return [ card( 'Lecture en cours…', '' ) ];
	}
	function go( name ) {
		tab = name;
		notes = [];
		window.location.hash = name;
		render();
		window.scrollTo( 0, 0 );
	}
	function render() {
		root.textContent = '';
		add( root, [
			h( 'div', { class: 'awp-top' }, h( 'strong', {}, 'Accélérateur WP' ), h( 'div', { class: 'awp-row' }, btn( 'Vider le cache', function () {
				return api( '/purge' ).then( function () {
					note( 'Cache vidé, y compris celui d\'Elementor.' );
				} );
			} ) ) ),
			h( 'div', { class: 'awp-tabs', role: 'tablist' }, TABS.map( function ( t ) {
				return h( 'button', { type: 'button', role: 'tab', 'aria-selected': String( tab === t[ 0 ] ), on: { click: function () {
					go( t[ 0 ] );
				} } }, t[ 1 ] );
			} ) ),
			h( 'div', { id: 'awp-notes', 'aria-live': 'polite' } )
		] );
		body = h( 'div', { role: 'tabpanel' } );
		root.appendChild( body );
		add( body, TABS.filter( function ( t ) {
			return t[ 0 ] === tab;
		} )[ 0 ][ 2 ]() );
		showNotes();
	}

	var wanted = window.location.hash.slice( 1 );
	if ( TABS.some( function ( t ) {
		return t[ 0 ] === wanted;
	} ) ) {
		tab = wanted;
	}
	get( '/state' ).then( function ( s ) {
		S = s;
		if ( Array.isArray( S.plugins ) ) {
			S.plugins = {};
		}
		render();
	} ).catch( function ( e ) {
		root.textContent = why( e );
	} );
} )();
