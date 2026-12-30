# Ivanti Neurons for ITSM vers GLPI

Ce connecteur entrant s’exécute dans UXConnector sur **GLPI 11.x**. Il lit l’API Ivanti OData du tenant avec un compte technique. Les objets disponibles, leur nom technique et leur visibilité dépendent du rôle Ivanti et de la configuration du client. Le contrôle d’installation du plugin impose GLPI 11.x et PHP 8.2 ou ultérieur. GLPI 12 nécessite un portage et une recette distincts.

## Créer et activer la connexion

1. Dans la console de configuration Ivanti, ouvrir **Configure > Security Controls > API Keys**. Choisir ou créer un groupe de clés, puis **Add API Key**. Cocher **Activated**, choisir le compte technique dans **On Behalf Of** et son rôle de lecture dans **In Role**. Enregistrer et conserver la **Reference ID** dans le coffre prévu.
2. Dans **Outils > UXConnector > Connexions > Nouvelle connexion**, choisir **Ivanti Neurons for ITSM**. Renseigner le nom et l’URL HTTPS exacte de l’instance, préfixe applicatif inclus si nécessaire. Choisir **Clé REST Ivanti** et coller uniquement la Reference ID dans le champ du secret. Le plugin compose l’en-tête `Authorization: rest_api_key=…`. Pour un essai sur un tenant OIDC, le mode **Jeton Bearer statique** accepte aussi un JWT émis par Ivanti. Il faut remplacer ce jeton à son expiration.
3. Enregistrer, **Tester** puis **Activer**. Le chemin proposé est `/api/odata/businessobject/incidents?$select=RecId&$top=1`. Une réponse HTTP 2xx valide cette lecture. Contrôler ensuite les droits sur chaque collection retenue avec un enregistrement connu. Les secrets restent dans le stockage protégé existant du plugin.
4. Dans la fiche de la connexion, section **Interactions**, choisir le modèle. Renseigner l’identifiant de l’entité GLPI cible et le filtre OData de recette, décocher **Activer immédiatement**, puis cliquer sur **Créer l’interaction**. Commencer avec un identifiant connu, par exemple `RecId eq '0123456789ABCDEF0123456789ABCDEF'`, à remplacer par l’identifiant du tenant. L’activation de la connexion seule ne crée aucun ticket. Après vérification des paramètres, revenir à la fiche de connexion, activer le job et choisir **Exécuter maintenant**. Contrôler le résultat dans **Historique** avant de planifier les passages suivants.

[Clés API Ivanti](https://help.ivanti.com/ht/help/en_us/ism/2026/admin-user/Content/Configure/API/Using-REST-API-Key.htm) · [Connexion par JWT](https://help.ivanti.com/ht/help/en_us/ism/2026/admin-user/Content/Configure/API/OIDC-Log-In.htm) · [Métadonnées des objets](https://help.ivanti.com/ht/help/en_us/ism/2026/admin-user/Content/Configure/API/Metadata.htm)

## Ordre et périmètre des imports

| Modèle | Paramétrage et résultat |
| --- | --- |
| Utilisateurs | Vérifier les champs de l’objet Employee, notamment le login. Rapprocher un login unique dont le compte GLPI est accessible dans l’entité choisie. À la création, GLPI peut appliquer son profil par défaut dans cette entité. Aucun rôle Ivanti n’est traduit en habilitation GLPI. |
| Groupes support | Importer les équipes de StandardUserTeam. Pour reprendre leurs membres, choisir la relation équipe → employés confirmée dans les métadonnées du tenant et lancer ce job après les utilisateurs. Les adhésions existantes sont conservées. |
| Catégories des incidents | Sélectionner la branche avec un filtre Ivanti, le champ libellé et l’identifiant du parent GLPI (0 pour une racine). Répéter par branche, parents d’abord. |
| Catégories des demandes | Indiquer la collection du catalogue et le champ libellé réellement exposés, puis le parent GLPI. La classification des offres peut différer de celle des incidents. |
| Ordinateurs, imprimantes, équipements réseau | Un modèle par type GLPI. Choisir la collection du sous-type CMDB et le champ du nom, vérifier la qualité du numéro de série. Les serveurs peuvent utiliser le modèle Ordinateurs. |
| Incidents, demandes | Un modèle par type. Renseigner la correspondance des statuts réels, par exemple `Logged=1\|Active=2\|Resolved=5\|Closed=6` si ces valeurs existent sur le tenant. Les numéros GLPI vont de 1 à 6. Une valeur inconnue est à corriger avant rejeu. Activer explicitement l’actualisation des statuts existants si la source doit faire autorité. |

Le numéro métier reste visible et recherchable dans le titre des tickets créés, par exemple `[Ivanti INC 12345]` ou `[Ivanti SR 000123]`. Le `RecId` reste la clé technique de reprise. L’identifiant externe du ticket GLPI inclut aussi la connexion et le type Ivanti pour distinguer des sources qui réutilisent le même `RecId`.

Pour chaque niveau **Impact**, **Urgence** ou **Priorité**, renseigner le champ Ivanti et sa table de correspondance, ou laisser les deux vides pour ignorer ce niveau. Exemple pour un champ `BusinessImpact` dont les deux valeurs ont été vérifiées sur le tenant : `Site=3|Company=5`. Les valeurs cibles GLPI vont de 1 à 5 pour l’impact et l’urgence, de 1 à 6 pour la priorité. Une valeur Ivanti sans correspondance place le ticket en rejet. Vérifier la priorité finale après application des règles et droits natifs GLPI.

Pour les demandes, renseigner le champ de référence vers la catégorie si le schéma l’expose. Pour les incidents, le rattachement aux CI déjà importés peut être activé après vérification de la relation `IncidentAssociatesCI`. Les relations demandeur, technicien, groupe et catégorie utilisent les identifiants déjà rapprochés. Les demandes de service et les incidents conservent des espaces d’identifiants distincts.

Les objets sont parcourus avec une projection de champs explicite et une pagination par décalage. Pour une reprise par période, renseigner un filtre borné sur `LastModDateTime`, par exemple `LastModDateTime ge 2026-12-01T00:00:00Z and LastModDateTime lt 2027-01-01T00:00:00Z`. Définir les bornes pour chaque passage. Cette version ne calcule pas automatiquement de nouvelle fenêtre temporelle. Pour récupérer des notes ou des fichiers ajoutés sur un ancien ticket, rejouer un périmètre incluant ce ticket.

## Suivis et pièces jointes

Pour régler la reprise, ouvrir le job **Incidents** ou **Demandes**, le mettre en pause s’il est actif, puis ouvrir **Modifier l’interaction > Planification du job**. Cocher ou décocher **Télécharger les pièces jointes et captures Ivanti**, enregistrer, puis réactiver le job. Répéter sur le second job si nécessaire. Un worker vérifie le réglage avant chaque nouvelle requête de fichier. Une requête déjà envoyée peut aller à son terme.

Le job lit les sous-types journal Notes et Email par l’identifiant et le type de leur parent. Il sélectionne les champs texte. Le suivi conserve la date et indique l’auteur Ivanti dans son contenu. Seule la valeur booléenne vraie de `PublishToWeb` autorise un suivi public. Un texte importé ne charge aucune image distante. Les tickets GLPI fusionnés demandent une vérification manuelle car GLPI peut propager un suivi vers d’autres tickets.

| Option du job Tickets | Effet |
| --- | --- |
| Récupération des PJ désactivée (par défaut) | Les tickets et leurs suivis texte sont traités. Le plugin ignore la liste des fichiers et le téléchargement et conserve les documents existants. |
| Récupération activée | Le plugin liste les fichiers du ticket ou de son journal sur l’instance authentifiée, vérifie leur parent et récupère chaque fichier par son identifiant. Les PJ des journaux sont rattachées au suivi concerné. Les PJ du ticket dont la visibilité source est indéterminée sont placées sur un suivi privé dédié. |

La limite effective par fichier est la plus petite des limites du moteur HTTP (10 Mio) et de la configuration Documents de GLPI. Le plugin vérifie le type autorisé par GLPI, le nom et le contenu du fichier. Une PJ rejetée ou indisponible produit un avertissement. Corriger la cause et rejouer le ticket pour compléter les fichiers manquants. Les documents déjà liés sont conservés. Le mode privé s’inscrit dans les permissions natives des documents GLPI, y compris les droits de lecture étendus des administrateurs.

Pour le bilan des pièces jointes, le journal GLPI `uxconnector-ivanti.log` contient une ligne de compteurs par page de lecture ou par ticket rejoué, identifiée par job et exécution. `added` et `already_linked` distinguent les créations des liens existants, `rejected` et `errors` les refus de fichier des échecs techniques. `received_bytes` compte les octets des réponses de fichier HTTP 200 reçues par le connecteur, `imported_bytes` les octets enregistrés dans GLPI. Un passage avec les PJ désactivées affiche des compteurs nuls.

**Recette de préproduction**

La [collection Postman de lecture Ivanti](UXConnector_Ivanti_Recette.postman_collection.json) permet de contrôler le schéma, un incident témoin et les deux routes de pièces jointes. Renseigner l’URL du tenant, conserver la clé dans le coffre local de Postman et commencer avec `ivanti_download_attachments=false`. Le réglage de Postman est indépendant de la case du job.

Dans GLPI, tester une note publique, une note privée, deux fichiers homonymes, un échec de téléchargement et un deuxième passage. Vérifier la visibilité avec un demandeur et un technicien directement dans GLPI. Avec les PJ désactivées, contrôler qu’aucune requête vers les deux routes de pièces jointes n’est émise.

[Journaux Notes et sous-types](https://help.ivanti.com/ht/help/en_us/ism/2026/admin-user/Content/Configure/API/Creating-Group-Business-Objects-REST-API.htm) · [Liste des PJ par parent](https://docs.ivanti.com/rbvm-help/ivanti-neurons-for-itsm-connector-guide) · [Lecture du contenu d’une PJ](https://help.ivanti.com/ht/help/en_us/ism/2026/admin-user/Content/Configure/API/Get-Attachments.htm)

## Collecteurs de messagerie

Ivanti documente ses boîtes entrantes dans **Email Config > Inbox**. Aucune route d’export dédiée n’a été identifiée dans sa documentation REST. Relever les boîtes, dossiers et règles de routage, recréer les collecteurs et leur authentification dans GLPI, puis basculer une boîte à la fois. Dans une boîte pilote, arrêter le listener Ivanti avant d’activer le collecteur GLPI. Vérifier qu’un nouveau message crée un seul ticket, que la réponse à une notification GLPI ajoute un suivi au bon ticket et comment est traité un ancien fil Ivanti. Les jobs du catalogue ne copient ni les identifiants de messagerie ni la configuration des collecteurs.

[Boîtes entrantes Ivanti](https://help.ivanti.com/ht/help/en_US/ISM/2026/Admin-User/Content/Configure/Email/Inbox_Configuration.htm)

## Périmètres à valider avec le client

Le catalogue couvre les journaux Notes et Email. La reprise des tâches natives, des solutions et des dates historiques de résolution ou de clôture demande un mapping supplémentaire. Pour le parc, les modèles fournis couvrent le nom et le numéro de série. Les correspondances de modèle, d’emplacement et d’utilisateur du matériel sont à définir selon la CMDB du tenant.
