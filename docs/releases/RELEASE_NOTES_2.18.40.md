# UXConnector 2.18.40

Correctif de distribution du 3 décembre 2026 pour GLPI 11.x et PHP 8.2 ou ultérieur.

Lors de l’installation de la 2.18.39 depuis le Marketplace, le pilote d’extraction PHP `PharData` pouvait tronquer le nom du fichier `OAuth2ClientCredentialsAuthenticationStrategy.php`. Le test de connexion Zendesk en OAuth2 par identifiants client échouait alors avant la demande de jeton.

La 2.18.40 utilise le format USTAR pour préserver le chemin complet. Avant publication, la chaîne de livraison extrait l’archive avec `PharData` et vérifie que PHP charge la classe OAuth2 depuis les fichiers extraits.

L’archive installable est `uxconnector-2.18.40.tar.gz`, accompagnée de son empreinte SHA-256. Pour les instances gérées, la mise à jour et la recette de la connexion Zendesk pourront être réalisées dès que le Marketplace proposera la version 2.18.40.
