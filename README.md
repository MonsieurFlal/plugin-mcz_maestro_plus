# MCZ Maestro+ pour Jeedom

Plugin Jeedom (4.4+) pour suivre et piloter vos **poêles à granulés MCZ connectés
Maestro+**, directement via le cloud MCZ avec le compte de l'application Maestro+.
Pas de Home Assistant, de MQTT, de jMQTT ni de Docker.

> Interface MCZ non officielle : elle peut changer sans préavis.

## Installation

1. Dans Jeedom, ajoutez la source GitHub du centre de mise à jour :
   dépôt `MonsieurFlal/plugin-mcz_maestro_plus`, branche `Stable` pour la
   version stable 1.0.
2. Installez et activez le plugin (identifiant `mczmaestro`).
3. **Plugins → Gestion des plugins → MCZ Maestro+ → Configuration** : saisissez
   l'e-mail et le mot de passe de votre compte Maestro+, puis sauvegardez.
   Ils sont chiffrés par Jeedom et jamais écrits dans les logs.
4. **Plugins → Energie → MCZ Maestro+**, cliquez sur **Synchroniser** : vos
   poêles sont créés avec leurs commandes. Relancer Synchroniser ajoute les
   commandes manquantes sans rien supprimer ni modifier de ce que vous avez
   personnalisé.

Prérequis : extension PHP cURL. Un seul compte MCZ est géré.

## Ce que fait le plugin

Les informations sont relues automatiquement **chaque minute** (commande
*Rafraîchir* pour une lecture immédiate). Les commandes proposées dépendent du
modèle de votre poêle : seules celles qu'il annonce sont créées.
Le polling retente une fois les erreurs transitoires, puis ne journalise une
panne qu'après dix échecs consécutifs (environ dix minutes). Un refus
d'identifiants est signalé immédiatement ; toutes les erreurs de polling sont
limitées à un message par équipement sur 24 h. Le retour à la normale reste
silencieux.

### Affichées par défaut

| Commande | Rôle |
|---|---|
| Température ambiante, Consigne | Mesure et consigne en °C |
| Modifier la consigne | Curseur 5–40 °C, pas de 0,5 |
| Mode de fonctionnement + 5 boutons (manuel, auto, confort, overnight, turbo) | Choix du mode |
| Allumer / Eteindre, Statut du poêle | Marche/arrêt |
| État StartStop, Activer / Désactiver le StartStop | Mode Start&Stop |
| Programmateur, Activer / Désactiver le programmateur | Programmation hebdomadaire (Chrono) |
| Température T1 / T2 (+ curseurs) | T1 = abaissement, T2 = confort du programmateur |
| Régler la vitesse du ventilateur 1 | Niveaux 0–5, selon les possibilités du modèle |
| Alarme, Rafraîchir | Dernière alarme, lecture immédiate |

### Masquées par défaut (à afficher si besoin)

État détaillé, vitesse mesurée du ventilateur (info), puissance (info et réglage
1–5), délais d'allumage/arrêt, hystérésis positive/négative (info et réglages),
température des fumées, connecté, en erreur, dernière communication,
acquittement d'alarme, **Synchroniser la date et l'heure** (envoie l'heure de
Jeedom au poêle).

Des types génériques Jeedom sont posés sur les commandes principales
(consigne, température, modes, marche/arrêt).

### Commandes manuelles

Le bouton **Ajouter une commande** de l'onglet Commandes fonctionne comme
d'habitude. Une commande ajoutée à la main n'est jamais supprimée par Synchroniser.

## Limites connues

- Les **plages horaires du programmateur** (jours, heures) ne sont pas encore
  gérables : seuls son activation et T1/T2 le sont. Éditez les plages dans
  l'application Maestro+.
- Les actions sont prises en compte par l'application avec un léger délai (cloud MCZ).
- Le mode économie d'énergie n'est pas encore implémenté.
- Les variantes spéciales **Auto** et **Silent** du ventilateur ne sont pas
  proposées par le curseur numérique.
- Les poêles de première génération (M1) ne sont pas pris en charge.

## Dépannage

- Activez le log en **debug** (Analyse → Logs → `mczmaestro`).
- *HTTP 400/401/403* : vérifiez e-mail et mot de passe.
- Une commande absente : relancez **Synchroniser**.
- La tuile **Offre-moi un café** sur la page du plugin permet de soutenir son auteur via PayPal (2 €).
- Le bouton **Exporter le modèle** (page du plugin) produit un JSON anonymisé
  utile pour signaler un problème avec un autre modèle de poêle.

## Pour les développeurs

Documentation : [site du plugin](https://monsieurflal.github.io/jeedom_docs/plugin-mcz_maestro_plus/fr_FR/).
Historique des changements :
[changelog](https://monsieurflal.github.io/jeedom_docs/plugin-mcz_maestro_plus/fr_FR/changelog).
Tests hors ligne : `php tests/scaffold_test.php` et
`node --check desktop/js/mczmaestro.js`.
L'intégration [Home Assistant de Robbe-B](https://github.com/Robbe-B/maestro_mcz)
a servi de référence pour le protocole (aucun code repris).

## Licence

GPL-3.0-or-later, voir `LICENSE`. Interface basée sur le
[template officiel Jeedom](https://github.com/jeedom/plugin-template).
