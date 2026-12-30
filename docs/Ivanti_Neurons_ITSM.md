# Ivanti Neurons for ITSM vers GLPI

Ce connecteur entrant s’exécute dans UXConnector sur **GLPI 11.x**. Il lit l’API Ivanti OData du tenant avec un compte technique. Les objets effectivement disponibles, leur nom technique et leur visibilité dépendent du rôle Ivanti et de la configuration du client.

## Créer et activer la connexion

1. Dans la console de configuration Ivanti, ouvrir **Configure > Security Controls > API Keys**. Choisir ou créer un groupe de clés, puis **Add API Key**. Cocher **Activated**, choisir le compte technique dans **On Behalf Of** et son rôle de lecture dans **In Role**. Enregistrer et conserver la **Reference ID** dans le coffre prévu.
2. Dans **Outils > UXConnector > Connexions > Nouvelle connexion**, choisir **Ivanti Neurons for ITSM**. Renseigner le nom et l’URL HTTPS exacte de l’instance, préfixe applicatif inclus si nécessaire. Choisir **Clé REST Ivanti** et coller uniquement la Reference ID dans le champ du secret. Le plugin compose l’en-tête `Authorization: rest_api_key=…`. Pour un essai sur un tenant OIDC, le mode **Jeton Bearer statique** accepte aussi un JWT émis par Ivanti. Il faut remplacer ce jeton à son expiration.
3. Enregistrer, **Tester** puis **Activer**. Le chemin proposé est `/api/odata/businessobject/incidents?$select=RecId&$top=1`. Une réponse HTTP 2xx valide cette lecture. Contrôler ensuite les droits sur chaque collection retenue avec un enregistrement connu. Les secrets restent dans le stockage protégé existant du plugin.
4. Dans le catalogue de cette connexion, créer les interactions en pause. Choisir une entité GLPI fixe et un filtre OData de recette. Commencer avec un identifiant connu, par exemple `RecId eq '0123456789ABCDEF0123456789ABCDEF'`, à remplacer par l’identifiant du tenant. L’activation de la connexion seule ne crée aucun ticket.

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

Pour les demandes, renseigner le champ de référence vers la catégorie si le schéma l’expose. Pour les incidents, le rattachement aux CI déjà importés peut être activé après vérification de la relation `IncidentAssociatesCI`. Les relations demandeur, technicien, groupe et catégorie utilisent les identifiants déjà rapprochés. Les demandes de service et les incidents conservent des espaces d’identifiants distincts.

Les objets sont parcourus avec une projection de champs explicite et une pagination par décalage. Pour une reprise par période, renseigner un filtre borné sur `LastModDateTime`, par exemple `LastModDateTime ge 2026-12-01T00:00:00Z and LastModDateTime lt 2027-01-01T00:00:00Z`. Définir les bornes pour chaque passage. Cette version ne calcule pas automatiquement de nouvelle fenêtre temporelle. Pour récupérer des notes ou des fichiers ajoutés sur un ancien ticket, rejouer un périmètre incluant ce ticket.

## Suivis et pièces jointes

Le job lit les sous-types journal Notes et Email par l’identifiant et le type de leur parent. Il sélectionne les champs texte. Le suivi conserve la date et indique l’auteur Ivanti dans son contenu. Seule la valeur booléenne vraie de `PublishToWeb` autorise un suivi public. Un texte importé ne charge aucune image distante. Les tickets GLPI fusionnés demandent une vérification manuelle car GLPI peut propager un suivi vers d’autres tickets.

| Option du job Tickets | Effet |
| --- | --- |
| Récupération des PJ désactivée (par défaut) | Les tickets et leurs suivis texte sont traités. Le plugin ignore la liste des fichiers et le téléchargement et conserve les documents existants. |
| Récupération activée | Le plugin liste les fichiers du ticket ou de son journal sur l’instance authentifiée, vérifie leur parent et récupère chaque fichier par son identifiant. Les PJ des journaux sont rattachées au suivi concerné. Les PJ du ticket dont la visibilité source est indéterminée sont placées sur un suivi privé dédié. |

La limite effective par fichier est la plus petite des limites du moteur HTTP (10 Mio) et de la configuration Documents de GLPI. Le plugin vérifie le type autorisé par GLPI, le nom et le contenu du fichier. Une PJ rejetée ou indisponible produit un avertissement. Corriger la cause et rejouer le ticket pour compléter les fichiers manquants. Les documents déjà liés sont conservés. Le mode privé s’inscrit dans les permissions natives des documents GLPI, y compris les droits de lecture étendus des administrateurs.

**Recette de préproduction** — Tester une note publique, une note privée, deux fichiers homonymes, un échec de téléchargement et un deuxième passage. Vérifier la visibilité avec un demandeur et un technicien directement dans GLPI. Avec les PJ désactivées, contrôler qu’aucune requête vers les deux routes de pièces jointes n’est émise.

[Journaux Notes et sous-types](https://help.ivanti.com/ht/help/en_us/ism/2026/admin-user/Content/Configure/API/Creating-Group-Business-Objects-REST-API.htm) · [Liste des PJ par parent](https://docs.ivanti.com/rbvm-help/ivanti-neurons-for-itsm-connector-guide) · [Lecture du contenu d’une PJ](https://help.ivanti.com/ht/help/en_us/ism/2026/admin-user/Content/Configure/API/Get-Attachments.htm)

## Collecteurs de messagerie

Ivanti documente ses boîtes entrantes dans **Email Config > Inbox**. Aucune route d’export dédiée n’a été identifiée dans sa documentation REST. Relever les boîtes, dossiers et règles de routage, recréer les collecteurs et leur authentification dans GLPI, puis basculer une boîte à la fois. Les jobs du catalogue ne copient ni les identifiants de messagerie ni la configuration des collecteurs.

[Boîtes entrantes Ivanti](https://help.ivanti.com/ht/help/en_US/ISM/2026/Admin-User/Content/Configure/Email/Inbox_Configuration.htm)
