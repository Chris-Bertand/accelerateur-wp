<?php
defined( 'ABSPATH' ) || exit;

/** Passe le site en revue et classe les corrections par effet attendu. */
class AWP_Audit {

	private $items = array();

	/**
	 * $weight : importance dans la note, de 1 à 10.
	 * $action : setting|elementor|tab|link|none, avec sa cible.
	 */
	private function add( $cat, $label, $status, $value, $why, $weight = 3, array $action = array() ) {
		$this->items[] = array( 'cat' => $cat, 'label' => $label, 'status' => $status, 'value' => (string) $value, 'why' => $why, 'weight' => $weight, 'action' => $action );
	}

	private static function setting( $key ) {
		$schema = AWP_Settings::schema();
		return array( 'type' => 'setting', 'key' => $key, 'label' => 'Activer', 'name' => $schema[ $key ]['label'] );
	}

	private static function tab( $tab, $label ) {
		return array( 'type' => 'tab', 'key' => $tab, 'label' => $label );
	}

	public static function run() {
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 180 );
		}
		$a    = new self();
		$page = AWP_Analyzer::analyze( home_url( '/' ) );
		$a->server( $page );
		$a->page( $page );
		$a->elementor();
		$a->database();
		$a->images();
		$a->plugins();

		$total = 0;
		$got   = 0;
		foreach ( $a->items as $i ) {
			if ( 'info' !== $i['status'] ) {
				$total += $i['weight'];
				$got   += array( 'good' => 1, 'warn' => 0.4, 'bad' => 0 )[ $i['status'] ] * $i['weight'];
			}
		}
		$order = array( 'bad' => 0, 'warn' => 1, 'info' => 2, 'good' => 3 );
		usort( $a->items, function ( $x, $y ) use ( $order ) {
			return array( $order[ $x['status'] ], -$x['weight'] ) <=> array( $order[ $y['status'] ], -$y['weight'] );
		} );
		$out = array(
			'time'  => time(),
			'score' => $total ? (int) round( 100 * $got / $total ) : 0,
			'items' => $a->items,
			'page'  => is_wp_error( $page ) ? null : AWP_Analyzer::summary( $page ),
			'error' => is_wp_error( $page ) ? $page->get_error_message() : '',
		);
		update_option( 'awp_last_audit', $out, false );
		if ( ! is_wp_error( $page ) ) {
			AWP_Vitals::save( 'audit', home_url( '/' ), array( 'score' => $out['score'] ) + $out['page'] );
		}
		return $out;
	}

	private function server( $page ) {
		$v = PHP_VERSION;
		$this->add( 'Serveur', 'Version de PHP', version_compare( $v, '8.3', '>=' ) ? 'good' : ( version_compare( $v, '8.1', '>=' ) ? 'warn' : 'bad' ), $v, 'Une version récente exécute WordPress plus vite. Elle se change dans l\'espace client de votre hébergeur. Testez d\'abord sur une copie du site.', 6 );

		$mem = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		$ok  = $mem < 0 || $mem >= 256 * MB_IN_BYTES;
		$this->add( 'Serveur', 'Mémoire disponible pour PHP', $ok ? 'good' : 'warn', $mem < 0 ? 'illimitée' : AWP_Util::size( $mem ), 'Elementor recommande au moins 256 Mo, 512 Mo avec beaucoup d\'extensions.', 3 );

		$op = function_exists( 'opcache_get_status' ) ? @opcache_get_status( false ) : false;
		$on = $op ? ! empty( $op['opcache_enabled'] ) : (bool) ini_get( 'opcache.enable' );
		$this->add( 'Serveur', 'OPcache', $on ? 'good' : 'bad', $on ? 'actif' : 'inactif', 'Garde le code PHP prêt à l\'emploi. S\'active chez l\'hébergeur, gratuitement.', 7 );

		$obj = wp_using_ext_object_cache();
		$this->add( 'Serveur', 'Cache d\'objets (Redis ou Memcached)', $obj ? 'good' : 'info', $obj ? 'actif' : 'absent', 'Utile pour une boutique ou un espace membre. Demandez à votre hébergeur s\'il propose Redis.', 2 );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			$this->add( 'Serveur', 'Mode débogage', 'warn', 'actif', 'À désactiver sur un site en ligne : passez WP_DEBUG à false dans wp-config.php.', 2 );
		}

		if ( is_wp_error( $page ) ) {
			$this->add( 'Serveur', 'Lecture de la page d\'accueil', 'info', 'impossible', $page->get_error_message() . ' Les contrôles de la page ne sont pas compris dans la note.', 1 );
			return;
		}
		$t = $page['ttfb'];
		$this->add( 'Serveur', 'Temps de réponse de l\'accueil', $t <= 200 ? 'good' : ( $t <= 600 ? 'warn' : 'bad' ), $t . ' ms', 'Temps pour fabriquer la page, mesuré depuis le serveur lui-même. Le trajet jusqu\'au visiteur s\'y ajoute.', 9, AWP_Settings::get( 'page_cache' ) ? self::tab( 'plugins', 'Trouver l\'extension en cause' ) : self::setting( 'page_cache' ) );
		$c = $page['cache_hit'];
		$this->add( 'Serveur', 'Cache de pages', $c ? 'good' : 'bad', $c ? 'actif' : 'non détecté', $page['cookies'] && ! $c ? 'Une extension pose un cookie à chaque visite, ce qui empêche la mise en cache.' : 'Sans cache, WordPress et Elementor reconstruisent la page à chaque visite.', 10, $c || AWP_Settings::get( 'page_cache' ) ? array() : self::setting( 'page_cache' ) );
		$z = $page['compressed'];
		$this->add( 'Serveur', 'Compression des pages', $z ? 'good' : 'bad', $z ? $z : 'absente', 'La compression divise souvent le poids du texte par quatre.', 7, $z ? array() : self::setting( 'browser_cache' ) );

		foreach ( $page['assets'] as $asset ) {
			if ( ! $asset['external'] && 'css' === $asset['type'] ) {
				$css = AWP_Util::fetch( 0 === strpos( $asset['url'], '/' ) ? AWP_Util::origin() . $asset['url'] : $asset['url'] );
				if ( $css['ok'] ) {
					preg_match( '/max-age=(\d+)/', $css['headers']['cache-control'] ?? '', $m );
					$age = (int) ( $m[1] ?? max( 0, strtotime( $css['headers']['expires'] ?? '' ) - time() ) );
					$ok  = $age >= 30 * DAY_IN_SECONDS;
					$this->add( 'Serveur', 'Conservation des fichiers par le navigateur', $ok ? 'good' : 'warn', $age ? human_time_diff( 0, $age ) : 'aucune durée', 'Un visiteur qui revient ne retélécharge pas vos fichiers.', 5, $ok ? array() : self::setting( 'browser_cache' ) );
				}
				break;
			}
		}
		if ( $page['http'] && 0 === strpos( home_url(), 'https' ) ) {
			$ok = version_compare( $page['http'], '2', '>=' );
			$this->add( 'Serveur', 'Protocole HTTP', $ok ? 'good' : 'info', 'HTTP/' . $page['http'], 'HTTP/2 charge plusieurs fichiers à la fois. Si votre site passe par un proxy, cette mesure peut être faussée.', 3 );
		}
	}

	private function page( $p ) {
		if ( is_wp_error( $p ) ) {
			return;
		}
		$see = self::tab( 'page', 'Voir le détail' );
		$n   = $p['dom'];
		$this->add( 'Page d\'accueil', 'Nombre d\'éléments', $n <= 1000 ? 'good' : ( $n <= 1800 ? 'warn' : 'bad' ), number_format_i18n( $n ), 'Une page chargée en éléments réagit moins vite aux clics. Remplacez les sections imbriquées par des conteneurs et retirez ce qui est masqué sur certains écrans.', 5, $n <= 1000 ? array() : self::tab( 'elementor', 'Voir les pages lourdes' ) );
		$b = $p['css']['blocking'] + $p['js']['blocking'];
		$this->add( 'Page d\'accueil', 'Fichiers qui bloquent l\'affichage', $b <= 8 ? 'good' : ( $b <= 20 ? 'warn' : 'bad' ), $b, 'Le navigateur attend ces fichiers avant d\'afficher quoi que ce soit.', 7, $b <= 8 ? array() : ( AWP_Settings::get( 'inline_css' ) ? $see : self::setting( 'inline_css' ) ) );
		$j = $p['js']['gz'];
		$this->add( 'Page d\'accueil', 'Poids du JavaScript', $j <= 200 * KB_IN_BYTES ? 'good' : ( $j <= 400 * KB_IN_BYTES ? 'warn' : 'bad' ), AWP_Util::size( $j ), 'Le JavaScript est la première cause d\'une page lente à réagir, surtout sur mobile. Poids compressé, fichiers externes non compris.', 7, $j <= 200 * KB_IN_BYTES ? array() : ( AWP_Settings::get( 'defer_js' ) ? $see : self::setting( 'defer_js' ) ) );
		$c = $p['css']['gz'];
		$this->add( 'Page d\'accueil', 'Poids du CSS', $c <= 100 * KB_IN_BYTES ? 'good' : ( $c <= 200 * KB_IN_BYTES ? 'warn' : 'bad' ), AWP_Util::size( $c ), 'Poids compressé. Les extensions d\'éléments pour Elementor chargent souvent tout leur CSS sur chaque page.', 4, $c <= 100 * KB_IN_BYTES ? array() : $see );
		$w = $p['images']['weight'];
		$this->add( 'Page d\'accueil', 'Poids des images', $w <= MB_IN_BYTES ? 'good' : ( $w <= 2.5 * MB_IN_BYTES ? 'warn' : 'bad' ), AWP_Util::size( $w ), 'Images présentes dans le HTML, sans les images de fond.', 6, $w <= MB_IN_BYTES ? array() : self::tab( 'images', 'Alléger les images' ) );
		if ( $p['images']['first_lazy'] ) {
			$this->add( 'Page d\'accueil', 'Première image en chargement différé', 'warn', 'oui', 'La première image, souvent le logo ou le visuel principal, doit se charger immédiatement.', 4 );
		}
		if ( $p['images']['no_size'] ) {
			$this->add( 'Page d\'accueil', 'Images sans dimensions', 'warn', $p['images']['no_size'], 'La page bouge pendant le chargement, ce que Google pénalise.', 3, AWP_Settings::get( 'img_dimensions' ) ? array() : self::setting( 'img_dimensions' ) );
		}
		$h = array_diff( $p['hosts'], array( 'fonts.googleapis.com', 'fonts.gstatic.com' ) );
		if ( $h ) {
			$this->add( 'Page d\'accueil', 'Services externes', count( $h ) <= 3 ? 'info' : 'warn', implode( ', ', array_slice( $h, 0, 6 ) ), 'Leur vitesse ne dépend pas de vous. Gardez seulement ceux dont vous vous servez.', 4, AWP_Settings::get( 'delay_js' ) ? array() : self::setting( 'delay_js' ) );
		}
		if ( in_array( 'fonts.googleapis.com', $p['hosts'], true ) && ! AWP_Elementor::active() ) {
			$this->add( 'Page d\'accueil', 'Google Fonts', 'warn', implode( ', ', $p['fonts'] ), 'Chaque police ajoute une connexion externe.', 3, AWP_Settings::get( 'fonts_swap' ) ? array() : self::setting( 'fonts_swap' ) );
		}
	}

	private function elementor() {
		if ( ! AWP_Elementor::active() ) {
			$this->add( 'Elementor', 'Elementor', 'info', 'non détecté', 'Les contrôles propres à Elementor sont ignorés.', 1 );
			return;
		}
		foreach ( AWP_Elementor::status() as $key => $s ) {
			$this->add( 'Elementor', $s['label'], $s['ok'] ? 'good' : 'warn', $s['ok'] ? 'actif' : 'inactif', $s['why'], $s['safe'] ? 4 : 3, $s['ok'] ? array() : array( 'type' => 'elementor', 'key' => $key, 'label' => 'Corriger', 'name' => $s['label'] ) );
		}
		$video = 0;
		$bg    = 0;
		$heavy = array();
		foreach ( AWP_Elementor::pages() as $p ) {
			$video += $p['videos'];
			$bg    += $p['bg_videos'];
			if ( $p['elements'] > 250 ) {
				$heavy[] = $p['title'];
			}
		}
		if ( $video ) {
			$this->add( 'Elementor', 'Vidéos chargées d\'emblée', 'warn', $video, 'Dans chaque widget Vidéo, activez « Lazy Load » avec une image de couverture. Le lecteur ne se charge alors qu\'au clic.', 5, self::tab( 'elementor', 'Voir les pages' ) );
		}
		if ( $bg ) {
			$this->add( 'Elementor', 'Vidéos en arrière-plan', 'warn', $bg, 'Très coûteuses sur mobile. Désactivez la lecture sur mobile dans le réglage du fond, ou remplacez-les par une image.', 5, self::tab( 'elementor', 'Voir les pages' ) );
		}
		if ( $heavy ) {
			$this->add( 'Elementor', 'Pages très chargées', 'warn', count( $heavy ), 'Plus de 250 éléments : ' . implode( ', ', array_slice( $heavy, 0, 4 ) ) . '.', 4, self::tab( 'elementor', 'Voir les pages' ) );
		}
	}

	private function database() {
		$db   = self::tab( 'database', 'Nettoyer' );
		$auto = AWP_Database::autoload_total();
		$s    = $auto['size'];
		$this->add( 'Base de données', 'Données lues à chaque page', $s <= 800000 ? 'good' : ( $s <= 2000000 ? 'warn' : 'bad' ), AWP_Util::size( $s ), 'WordPress conseille de rester sous 800 Ko. Certaines extensions y laissent des données même après leur suppression.', 6, $s <= 800000 ? array() : self::tab( 'database', 'Voir les options' ) );
		$r = AWP_Database::count( 'revisions' );
		$this->add( 'Base de données', 'Révisions en trop', $r <= 100 ? 'good' : 'warn', number_format_i18n( $r ), 'Avec Elementor, chaque révision contient la page entière.', 3, $r <= 100 ? array() : $db );
		$t = AWP_Database::count( 'transients' ) + AWP_Database::count( 'orphan_meta' );
		$this->add( 'Base de données', 'Données périmées ou orphelines', $t <= 500 ? 'good' : 'warn', number_format_i18n( $t ), 'Elles n\'ont plus d\'utilité et grossissent les tables.', 2, $t <= 500 ? array() : $db );
		$old = array_filter( AWP_Database::tables(), function ( $x ) {
			return 'myisam' === strtolower( $x['engine'] );
		} );
		if ( $old ) {
			$this->add( 'Base de données', 'Tables à l\'ancien format', 'warn', count( $old ), 'Le format MyISAM bloque la table entière à chaque écriture. InnoDB ne le fait pas.', 3, self::tab( 'database', 'Voir les tables' ) );
		}
	}

	private function images() {
		$i = AWP_Images::overview();
		if ( $i['total'] ) {
			$left = $i['total'] - $i['converted'];
			$this->add( 'Images', 'Images au format WebP', ! $left ? 'good' : 'warn', $i['converted'] . ' sur ' . $i['total'], 'Le WebP pèse en général nettement moins lourd que le JPEG, à qualité proche.', 6, $left ? self::tab( 'images', 'Convertir' ) : array() );
			if ( ! $left && ! AWP_Settings::get( 'webp_serve' ) && $i['saved'] > 0 ) {
				$this->add( 'Images', 'Images WebP envoyées aux visiteurs', 'warn', 'non', 'Vos images sont converties mais pas encore utilisées.', 6, self::setting( 'webp_serve' ) );
			}
		}
	}

	private function plugins() {
		$n = count( (array) get_option( 'active_plugins', array() ) );
		$this->add( 'Extensions', 'Extensions actives', $n <= 25 ? 'good' : 'warn', $n, 'Le nombre compte moins que ce que chacune consomme.', 2, self::tab( 'plugins', 'Mesurer les extensions' ) );
		$caches = array_unique( array_merge( ...array_values( AWP_Compat::conflicts() ) ) );
		if ( count( $caches ) > 1 ) {
			$this->add( 'Extensions', 'Outils de cache en double', 'bad', implode( ', ', $caches ), 'Deux outils de cache se gênent. Gardez-en un seul.', 6, array( 'type' => 'link', 'key' => admin_url( 'plugins.php' ), 'label' => 'Ouvrir les extensions' ) );
		}
		$packs = array( 'essential-addons-for-elementor-lite', 'essential-addons-elementor', 'premium-addons-for-elementor', 'elementskit-lite', 'elementskit', 'bdthemes-element-pack', 'bdthemes-element-pack-lite', 'happy-elementor-addons', 'jet-elements', 'royal-elementor-addons', 'ultimate-elementor', 'the-plus-addons-for-elementor-page-builder', 'powerpack-elements', 'powerpack-lite-for-elementor', 'header-footer-elementor', 'exclusive-addons-for-elementor', 'master-addons', 'unlimited-elements-for-elementor' );
		$found = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( in_array( strtok( $file, '/' ), $packs, true ) ) {
				$found[] = strtok( $file, '/' );
			}
		}
		if ( count( $found ) > 1 ) {
			$this->add( 'Extensions', 'Plusieurs packs de widgets Elementor', 'warn', count( $found ), 'Présents : ' . implode( ', ', $found ) . '. Un seul pack suffit souvent. Dans leurs réglages, désactivez les widgets dont vous ne vous servez pas.', 5, self::tab( 'plugins', 'Mesurer les extensions' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/update.php';
		$up = count( (array) get_plugin_updates() );
		$this->add( 'Extensions', 'Mises à jour en attente', $up ? 'info' : 'good', $up, 'Les nouvelles versions corrigent aussi des lenteurs. Faites une sauvegarde avant.', 2, $up ? array( 'type' => 'link', 'key' => admin_url( 'update-core.php' ), 'label' => 'Voir les mises à jour' ) : array() );
	}
}
