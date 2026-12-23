=== Accélérateur WP – audit et vitesse pour Elementor ===
Requires at least: 6.6
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPL-2.0-or-later

== Mise en route ==
1. Sauvegardez le site (fichiers et base de données).
2. Extensions > Ajouter > Téléverser une extension, puis activez-la. Rien ne change à ce stade.
3. Menu Accélérateur > Analyser mon site.
4. Appliquez le niveau prudent, ou « Remplacer WP-Optimize » si cette extension est active.
5. Vérifiez le site dans une fenêtre de navigation privée.

== En cas de souci ==
* Ajoutez ?awp_off=1 à l'adresse d'une page pour la voir sans optimisation.
* « Tout désactiver » sur le tableau de bord remet le site dans son état normal.
* Désactiver l'extension retire son cache, ses règles .htaccess et sa ligne dans wp-config.php.

* Avant de supprimer définitivement l'extension, onglet Images > Supprimer les versions WebP pour libérer la place.

== Limites ==
* Le cache de pages ne gère pas les réseaux de sites (multisite).
* Le cache par rôle, par utilisateur et par pays n'est pas proposé.

Contient matthiasmullie/minify et path-converter (licence MIT, voir lib/minify/LICENSE).
