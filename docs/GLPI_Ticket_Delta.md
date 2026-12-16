# Synchroniser les tickets d’une production GLPI avec son clone

Le job **TicketDelta** prépare une future production GLPI 11 à partir d’une copie cohérente de la base et des documents de la production actuelle. Il conserve les identifiants natifs, dont le numéro utilisé dans les courriels et les URL des tickets. Toutes les entités de l’instance sont concernées.

## Données reprises

| Périmètre | Données |
| --- | --- |
| Ticket | Description et texte enrichi, statut et réouverture, corbeille, catégorie, priorité, urgence, impact, dates, source de la demande, échéances et compteurs SLA/OLA |
| Acteurs et relations | Demandeurs, observateurs, intervenants, groupes, fournisseurs, liens entre tickets, équipements associés, contrats, problèmes, changements et projets |
| Chronologie | Suivis publics et privés, auteurs, dates de création et de modification, tâches et planification, temps passé, affectations, étapes et réponses de validation, solutions et approbations, attente, rappels, coûts et satisfaction |
| Historique | Événements natifs des tickets et de leurs éléments de chronologie, y compris les anciennes et nouvelles valeurs. Les identifiants techniques du journal global peuvent être différents sur la cible. |
| Documents | Contenu binaire, nom, type, empreinte SHA-1 GLPI, tag des images intégrées et liens vers le ticket, le suivi, la tâche, la validation ou la solution. Un document partagé conserve ses différents rattachements. Un document de type lien conserve son URL. |

Le job lit les tables natives et le stockage documentaire GLPI. Les données propres aux plugins, les réponses détaillées stockées dans le module Formulaires, les files d’envoi de mails et de webhooks, les référentiels d’utilisateurs, de groupes et d’actifs ont leur propre cycle de reprise. Les URL absolues saisies dans du texte restent telles quelles.

## Préparer le clone

1. Restaurer la base et les fichiers sur une cible réservée à la bascule. Conserver les identifiants des référentiels. Les tickets d’essai se créent sur un environnement de recette distinct. Désactiver les collecteurs, envois et intégrations sortantes sur la future production.
2. Installer la branche du plugin sur la cible. Si celle-ci est déjà en version 2.18.40, rejouer son installation avec `php bin/console plugin:install --force --username=<administrateur> uxconnector` pour enregistrer la table de suivi et l’action automatique. Activer le plugin.
3. Donner à la cible un accès SQL en lecture seule aux tables concernées sur la source et monter le répertoire documentaire source en lecture seule. La cible utilise sa connexion GLPI habituelle et son propre répertoire de fichiers. Le job ne requiert aucune installation sur la source.
4. Placer le fichier suivant dans `GLPI_CONFIG_DIR/uxconnector-ticket-delta.json` sur la cible, avec des droits `0600` ou `0640` pour le compte d’exploitation. `target_server` est la valeur de `SELECT @@hostname` sur le serveur SQL cible. Pour une connexion locale par socket, renseigner `source_socket` à la place de `source_host`, `source_port` et `source_ca`.

```json
{
  "source_host": "sql-prod.example.org",
  "source_port": 3306,
  "source_ca": "/etc/glpi/ca-sql.pem",
  "source_user": "glpi_delta_lecture",
  "source_password": "<secret du compte de lecture>",
  "source_database": "glpi_prod",
  "source_documents": "/mnt/glpi-prod-files-ro",
  "target_server": "sql-preprod",
  "target_database": "glpi_preprod"
}
```

## Initialiser, exécuter et contrôler

Sur le clone fraîchement restauré, **avant toute modification de ses tickets**, enregistrer les empreintes des données clonées. L’initialisation fait confiance à la provenance de cette sauvegarde. Elle refuse de remplacer un état déjà initialisé. Les documents déjà présents sont contrôlés, les fichiers manquants peuvent être copiés depuis la source.

```sh
php bin/console plugins:uxconnector:ticket-delta initialize
php bin/console plugins:uxconnector:ticket-delta sync
php bin/console plugins:uxconnector:ticket-delta verify
```

Pour exécuter le delta périodiquement, activer **Configuration > Actions automatiques > TicketDelta** sur la cible. La tâche est installée désactivée, en mode CLI, avec un intervalle proposé de cinq minutes. Elle utilise l’ordonnanceur GLPI de la DSI. L’activation de la tâche et les trois commandes ci-dessus constituent les points d’entrée de ce job d’infrastructure. Les connexions HTTP du catalogue UXConnector servent aux autres types d’import.

Chaque passage lit une vue cohérente de la source. Il compare les empreintes par pages, y compris pour les lignes dont GLPI ne met pas à jour la date du ticket parent. Le transfert des données détaillées et les écritures concernent les écarts. La comparaison relit le périmètre à chaque passage. Mesurer sa durée et sa charge SQL sur le volume réel avant de retenir la fréquence. `verify` contrôle également les données supplémentaires de la cible et relit les fichiers pour vérifier leurs empreintes.

Une collision de numéro, une modification concurrente du même enregistrement sur la cible, une référence contrôlée absente, un fichier indisponible ou une incompatibilité de schéma arrête le passage. Les données SQL et les empreintes de reprise sont validées dans une seule transaction. Les fichiers vérifiés sont publiés à leur emplacement définitif avant la validation SQL. Une interruption peut laisser un fichier sans lien que le passage suivant réutilise. Les reprises n’envoient aucun courriel GLPI et ne rejouent aucune règle métier.

Les deux instances doivent partager les mêmes référentiels et les schémas des tables transférées doivent être compatibles avec le contrôle des colonnes. Une différence de définition arrête le job avant la copie. Les identifiants pointant vers des objets externes supposent que le même identifiant désigne le même objet dans les deux instances. Une purge définitive d’un ticket source exige une réconciliation explicite. Le passage à la corbeille, la restauration et le retrait d’une affectation sont synchronisés.

## Dernier passage avant bascule

Suspendre les écritures des utilisateurs, collecteurs, intégrations et tâches métier sur la source. Attendre la fin d’un éventuel passage déjà lancé, exécuter `sync` puis `verify` et conserver les résultats. Avant d’ouvrir la cible, désactiver son action TicketDelta et retirer son fichier de configuration local. Vérifier depuis le portail un ticket historique et ses pièces jointes, puis réactiver les flux sur la nouvelle production. Une sauvegarde complète reste nécessaire pour restaurer les données hors du périmètre du job.

## Test d’intégration

`tests/Integration/TicketDeltaMariaDb.php` crée deux bases temporaires aléatoires sur un serveur de test et les supprime à la fin. Définir `UXC_TEST_GLPI_SCHEMA` (chemin vers `install/mysql/glpi-empty.sql`), `UXC_TEST_DB_HOST`, `UXC_TEST_DB_PORT`, `UXC_TEST_DB_USER` et `UXC_TEST_DB_PASSWORD`. Exécuter `php tests/Integration/TicketDeltaMariaDb.php` avec l’extension mysqli.
