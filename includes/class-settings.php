<?php
defined( 'ABSPATH' ) || exit;

/** Réglages, profils et journal des modifications annulables. */
class AWP_Settings {

	const OPTION  = 'awp_settings';
	const JOURNAL = 'awp_journal';

	/** Description complète des réglages : l'écran d'administration est construit à partir d'ici. */
	public static function schema() {
		return array(
			// --- Cache ---
			'page_cache'       => array( 'group' => 'cache', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Cache de pages', 'help' => 'Enregistre chaque page prête à l\'emploi. C\'est généralement le plus gros gain : le serveur n\'a plus à reconstruire la page à chaque visite. Les visiteurs connectés, le panier et le paiement ne sont jamais mis en cache.' ),
			'cache_ttl'        => array( 'group' => 'cache', 'type' => 'int', 'default' => 10, 'min' => 1, 'max' => 168, 'label' => 'Durée de vie du cache (heures)', 'help' => '10 heures est une valeur sûre : au-delà de 12 heures, certains formulaires peuvent refuser l\'envoi.' ),
			'cache_preload'    => array( 'group' => 'cache', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Préparer le cache à l\'avance', 'help' => 'Visite vos pages en arrière-plan après chaque vidage, pour que le premier visiteur profite aussi du cache.' ),
			'browser_cache'    => array( 'group' => 'cache', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Cache navigateur et compression', 'help' => 'Ajoute au fichier .htaccess les règles de compression et de conservation des fichiers. Fonctionne sur Apache et LiteSpeed. Le fichier est rétabli tout seul si le site ne répond plus.' ),
			'cache_mobile'     => array( 'group' => 'cache', 'type' => 'bool', 'default' => false, 'label' => 'Cache séparé pour les mobiles', 'help' => 'Utile seulement si votre thème envoie un contenu différent aux mobiles. Inutile avec Elementor dans la plupart des cas.' ),
			'cache_exclude'    => array( 'group' => 'cache', 'type' => 'text', 'default' => '', 'label' => 'Pages à ne jamais mettre en cache', 'help' => 'Un morceau d\'adresse par ligne, par exemple /mon-compte.' ),
			'speculation'      => array( 'group' => 'cache', 'type' => 'select', 'default' => 'default', 'level' => 'prudent', 'on' => 'prefetch', 'options' => array( 'default' => 'Réglage de WordPress', 'prefetch' => 'Précharger au survol', 'prerender' => 'Préparer la page entière au survol' ), 'label' => 'Navigation instantanée', 'help' => 'Charge la page suivante dès que le visiteur survole un lien. Très visible à l\'usage. Demande WordPress 6.8 ou plus.' ),

			// --- CSS et JavaScript ---
			'minify_css'       => array( 'group' => 'code', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Alléger les fichiers CSS', 'help' => 'Supprime les espaces et commentaires. Les fichiers déjà allégés sont laissés tels quels.' ),
			'inline_css'       => array( 'group' => 'code', 'type' => 'bool', 'default' => false, 'level' => 'avance', 'label' => 'Intégrer les petits fichiers CSS à la page', 'help' => 'Elementor charge de nombreux petits fichiers CSS, et la page attend chacun d\'eux avant de s\'afficher. Ils arrivent ainsi avec la page elle-même.' ),
			'minify_js'        => array( 'group' => 'code', 'type' => 'bool', 'default' => false, 'level' => 'avance', 'label' => 'Alléger les fichiers JavaScript', 'help' => 'Gain modeste. À vérifier sur vos menus, formulaires et carrousels.' ),
			'minify_html'      => array( 'group' => 'code', 'type' => 'bool', 'default' => false, 'level' => 'avance', 'label' => 'Alléger le HTML', 'help' => 'Retire les commentaires et les retours à la ligne inutiles.' ),
			'minify_exclude'   => array( 'group' => 'code', 'type' => 'text', 'default' => '', 'label' => 'Fichiers à ne pas alléger', 'help' => 'Un morceau d\'adresse par ligne.' ),
			'defer_js'         => array( 'group' => 'code', 'type' => 'bool', 'default' => false, 'level' => 'avance', 'label' => 'Reporter le JavaScript après l\'affichage', 'help' => 'La page s\'affiche avant de charger les scripts. WordPress vérifie les dépendances et laisse en place les scripts qui ne le supportent pas.' ),
			'defer_exclude'    => array( 'group' => 'code', 'type' => 'text', 'default' => "jquery-core\njquery-migrate", 'label' => 'Scripts à ne pas reporter', 'help' => 'Identifiants WordPress des scripts, un par ligne. Retirer jquery-core accélère encore, mais casse certains thèmes.' ),
			'delay_js'         => array( 'group' => 'code', 'type' => 'bool', 'default' => false, 'level' => 'avance', 'label' => 'Retarder les scripts externes', 'help' => 'Statistiques, publicité et messagerie ne se chargent qu\'au premier geste du visiteur. Fort effet sur la réactivité. Les visites sans aucun geste ne seront plus comptées dans vos statistiques.' ),
			'delay_patterns'   => array( 'group' => 'code', 'type' => 'text', 'default' => "googletagmanager.com\ngoogle-analytics.com\ngtag(\nconnect.facebook.net\nfbq(\nstatic.hotjar.com\nclarity.ms\ntawk.to\ncrisp.chat\nintercom\ntiktok.com\nsnap.licdn.com\npinimg.com\njs.hs-scripts.com\npagead2.googlesyndication.com", 'label' => 'Scripts externes à retarder', 'help' => 'Un morceau d\'adresse ou de code par ligne. N\'ajoutez pas votre bandeau de cookies.' ),
			'fonts_swap'       => array( 'group' => 'code', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Afficher le texte sans attendre Google Fonts', 'help' => 'Le texte apparaît tout de suite, puis prend sa police définitive.' ),
			'preload_urls'     => array( 'group' => 'code', 'type' => 'text', 'default' => '', 'label' => 'Fichiers à charger en priorité', 'help' => 'Adresse complète d\'une police (.woff2) ou d\'une image visible dès l\'arrivée, une par ligne. Trois au maximum pour rester utile.' ),

			// --- Images et vidéos ---
			'webp_serve'       => array( 'group' => 'media', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Servir les images en WebP', 'help' => 'Remplace JPEG et PNG par leur version WebP quand elle existe. Lancez d\'abord la conversion dans l\'onglet Images.' ),
			'webp_auto'        => array( 'group' => 'media', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Convertir les nouvelles images', 'help' => 'Crée la version WebP à chaque envoi d\'image. L\'original est conservé.' ),
			'webp_quality'     => array( 'group' => 'media', 'type' => 'int', 'default' => 82, 'min' => 50, 'max' => 95, 'label' => 'Qualité WebP', 'help' => '82 est visuellement proche de l\'original.' ),
			'lazy_images'      => array( 'group' => 'media', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Charger les images au défilement', 'help' => 'Complète WordPress et Elementor pour les images qu\'ils oublient.' ),
			'lazy_skip'        => array( 'group' => 'media', 'type' => 'int', 'default' => 3, 'min' => 0, 'max' => 20, 'label' => 'Premières images à charger tout de suite', 'help' => 'Logo et image principale doivent rester immédiats.' ),
			'img_dimensions'   => array( 'group' => 'media', 'type' => 'bool', 'default' => false, 'level' => 'avance', 'label' => 'Ajouter les dimensions manquantes', 'help' => 'Évite que la page saute pendant le chargement. À vérifier : certains thèmes peuvent déformer les images.' ),
			'lazy_iframes'     => array( 'group' => 'media', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Charger cartes et vidéos au défilement', 'help' => 'S\'applique aux contenus intégrés par iframe.' ),
			'youtube_facade'   => array( 'group' => 'media', 'type' => 'bool', 'default' => false, 'level' => 'avance', 'label' => 'Vidéos YouTube au clic', 'help' => 'Affiche une image et ne charge le lecteur qu\'au clic. Pour le widget Vidéo d\'Elementor, activez plutôt son option « Lazy Load ».' ),

			// --- Allègements WordPress ---
			'no_emojis'        => array( 'group' => 'wp', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Retirer le script des emojis', 'help' => 'Les emojis restent affichés par le navigateur.' ),
			'no_embeds'        => array( 'group' => 'wp', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Retirer le script d\'intégration', 'help' => 'Sert seulement à afficher les articles d\'autres sites WordPress.' ),
			'no_dashicons'     => array( 'group' => 'wp', 'type' => 'bool', 'default' => false, 'level' => 'avance', 'label' => 'Retirer Dashicons pour les visiteurs', 'help' => 'Police d\'icônes de l\'administration. À vérifier si votre thème s\'en sert.' ),
			'no_jquery_migrate' => array( 'group' => 'wp', 'type' => 'bool', 'default' => false, 'level' => 'avance', 'label' => 'Retirer jQuery Migrate', 'help' => 'Sert aux extensions anciennes. À vérifier sur vos carrousels et menus.' ),
			'heartbeat'        => array( 'group' => 'wp', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Ralentir les appels automatiques', 'help' => 'Espace les appels de fond de WordPress à 60 secondes et les retire du site public. L\'éditeur Elementor n\'est pas concerné.' ),

			// --- Base de données ---
			'keep_revisions'   => array( 'group' => 'db', 'type' => 'int', 'default' => 5, 'min' => 0, 'max' => 100, 'label' => 'Révisions à garder par page', 'help' => 'Chaque révision Elementor copie toute la page. Cinq suffisent pour revenir en arrière.' ),
			'limit_revisions'  => array( 'group' => 'db', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Limiter les futures révisions', 'help' => 'Applique la limite ci-dessus à chaque enregistrement.' ),
			'auto_clean'       => array( 'group' => 'db', 'type' => 'select', 'default' => 'never', 'options' => array( 'never' => 'Jamais', 'daily' => 'Chaque jour', 'weekly' => 'Chaque semaine' ), 'label' => 'Nettoyage planifié', 'help' => 'Lance les tâches cochées ci-dessous. Les éléments supprimés ne peuvent pas être récupérés.' ),
			'auto_tasks'       => array( 'group' => 'db', 'type' => 'multi', 'default' => array( 'transients', 'auto_drafts' ), 'options' => 'AWP_Database::task_labels', 'label' => 'Tâches du nettoyage planifié', 'help' => '' ),

			// --- Mesures ---
			'rum'              => array( 'group' => 'mesure', 'type' => 'bool', 'default' => false, 'level' => 'prudent', 'label' => 'Mesurer la vitesse chez vos visiteurs', 'help' => 'Relève l\'affichage, la réactivité et la stabilité. Aucun cookie, aucune adresse IP enregistrée, aucune donnée envoyée à un tiers.' ),
			'rum_sample'       => array( 'group' => 'mesure', 'type' => 'int', 'default' => 30, 'min' => 1, 'max' => 100, 'label' => 'Part des visites mesurées (%)', 'help' => '' ),
			'psi_key'          => array( 'group' => 'mesure', 'type' => 'string', 'default' => '', 'label' => 'Clé Google PageSpeed', 'help' => 'Gratuite et conseillée : sans clé, Google refuse souvent la demande.' ),

			// --- Cloudflare ---
			'cf_zone'          => array( 'group' => 'cloudflare', 'type' => 'string', 'default' => '', 'label' => 'Identifiant de zone Cloudflare', 'help' => 'Facultatif. Permet de vider aussi Cloudflare en même temps que le cache.' ),
			'cf_token'         => array( 'group' => 'cloudflare', 'type' => 'secret', 'default' => '', 'label' => 'Jeton d\'API Cloudflare', 'help' => 'Créez un jeton limité à « Purge du cache » pour ce site.' ),
		);
	}

	public static function all() {
		static $defaults = null;
		if ( null === $defaults ) {
			$defaults = wp_list_pluck( self::schema(), 'default' );
		}
		$saved = get_option( self::OPTION, array() );
		return array_merge( $defaults, is_array( $saved ) ? array_intersect_key( $saved, $defaults ) : array() );
	}

	public static function get( $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	private static function clean( $def, $value ) {
		switch ( $def['type'] ) {
			case 'bool':
				return rest_sanitize_boolean( $value );
			case 'int':
				return min( $def['max'], max( $def['min'], (int) $value ) );
			case 'select':
				return isset( $def['options'][ (string) $value ] ) ? (string) $value : $def['default'];
			case 'multi':
				return array_values( array_intersect( array_keys( call_user_func( $def['options'] ) ), (array) $value ) );
			case 'text':
				return implode( "\n", array_slice( AWP_Util::lines( wp_strip_all_tags( (string) $value ) ), 0, 200 ) );
			default:
				return sanitize_text_field( (string) $value );
		}
	}

	/**
	 * Enregistre des réglages et applique leurs effets (fichiers, tâches planifiées).
	 * Un réglage qui ne peut pas être appliqué reste désactivé et son motif est renvoyé.
	 */
	public static function update( array $changes ) {
		$schema = self::schema();
		$old    = self::all();
		$new    = $old;
		$errors = array();
		foreach ( $changes as $key => $value ) {
			if ( isset( $schema[ $key ] ) ) {
				$new[ $key ] = self::clean( $schema[ $key ], $value );
			}
		}

		$conflicts = AWP_Compat::conflicts();
		foreach ( array( 'page_cache' => 'cache', 'minify_css' => 'minify', 'inline_css' => 'minify', 'minify_js' => 'minify', 'minify_html' => 'minify', 'defer_js' => 'minify', 'delay_js' => 'minify' ) as $key => $kind ) {
			if ( $new[ $key ] && ! $old[ $key ] && ! empty( $conflicts[ $kind ] ) ) {
				$new[ $key ]    = false;
				$errors[ $key ] = sprintf( '« %s » reste désactivé : %s s\'en charge déjà. Deux outils sur la même tâche se gênent et peuvent casser l\'affichage.', $schema[ $key ]['label'], implode( ', ', $conflicts[ $kind ] ) );
			}
		}

		if ( $new['page_cache'] ) {
			$done = AWP_Cache::enable( $new );
			if ( is_wp_error( $done ) ) {
				$new['page_cache']    = false;
				$errors['page_cache'] = $done->get_error_message();
				AWP_Cache::disable();
			}
		} elseif ( $old['page_cache'] ) {
			AWP_Cache::disable();
		}

		if ( $new['browser_cache'] !== $old['browser_cache'] ) {
			$done = AWP_Cache::set_htaccess( $new['browser_cache'] );
			if ( is_wp_error( $done ) ) {
				$new['browser_cache']    = $old['browser_cache'];
				$errors['browser_cache'] = $done->get_error_message();
			}
		}

		update_option( self::OPTION, $new, true );
		if ( $new['rum'] ) {
			AWP_Vitals::install();
		}
		AWP_Database::reschedule();
		AWP_Cache::purge_all();
		return $errors;
	}

	/** Valeurs activées par un profil. « avance » comprend le profil prudent. */
	public static function preset( $level ) {
		$out = array();
		foreach ( self::schema() as $key => $def ) {
			if ( isset( $def['level'] ) ) {
				$on          = 'prudent' === $def['level'] || 'avance' === $level;
				$out[ $key ] = $on && 'aucun' !== $level ? ( $def['on'] ?? true ) : $def['default'];
			}
		}
		return $out;
	}

	/* ----- Journal : chaque changement d'option externe garde sa valeur précédente ----- */

	public static function change_option( $name, $value, $label ) {
		$missing = '__awp_absent__';
		$before  = get_option( $name, $missing );
		if ( $before === $value ) {
			return;
		}
		update_option( $name, $value );
		$journal   = get_option( self::JOURNAL, array() );
		$journal[] = array(
			'id'     => wp_generate_password( 10, false ),
			'time'   => time(),
			'label'  => $label,
			'option' => $name,
			'absent' => $before === $missing,
			'before' => $before === $missing ? null : $before,
		);
		update_option( self::JOURNAL, array_slice( $journal, -50 ), false );
	}

	public static function undo( $id ) {
		$journal = get_option( self::JOURNAL, array() );
		foreach ( $journal as $i => $entry ) {
			if ( $entry['id'] === $id ) {
				if ( $entry['absent'] ) {
					delete_option( $entry['option'] );
				} else {
					update_option( $entry['option'], $entry['before'] );
				}
				unset( $journal[ $i ] );
				update_option( self::JOURNAL, array_values( $journal ), false );
				AWP_Elementor::clear_cache();
				AWP_Cache::purge_all();
				return true;
			}
		}
		return false;
	}

	public static function on_activate() {
		// Rien n'est activé à l'installation : le site reste identique tant que rien n'est choisi.
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, wp_list_pluck( self::schema(), 'default' ), '', true );
			return;
		}
		$all = self::all();
		if ( $all['browser_cache'] ) {
			$all['browser_cache'] = false;
			update_option( self::OPTION, $all );
			self::update( array( 'browser_cache' => true ) );
		} else {
			self::update( array() );
		}
	}

	public static function on_deactivate() {
		AWP_Cache::disable();
		AWP_Cache::set_htaccess( false );
		AWP_Util::empty_dir( AWP_CACHE_DIR . '/min' );
		foreach ( array( 'awp_daily', 'awp_preload', 'awp_clean' ) as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}
}
