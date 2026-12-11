# Notes de recherche

| Sujet | Essentiel et choix du projet | Source |
|---|---|---|
| Debouncing | la recherche attend **300 ms sans nouvelle saisie** avant de soumettre le formulaire GET. | [MDN — Debounce](https://developer.mozilla.org/en-US/docs/Glossary/Debounce) |
| Fil d’Ariane | Situer la page dans la hiérarchie et permettre de remonter. Utiliser une navigation nommée et identifier la page courante. | [W3C — Breadcrumb](https://www.w3.org/WAI/ARIA/apg/patterns/breadcrumb/) |
| Validation | Le navigateur aide à saisir ; le serveur contrôle les données, car les vérifications du navigateur peuvent être contournées. | [OWASP — Input Validation](https://cheatsheetseries.owasp.org/cheatsheets/Input_Validation_Cheat_Sheet.html) |
| Protection CSRF | Vérifier un jeton lié à la session sur les opérations qui modifient les données. | [OWASP — CSRF](https://cheatsheetseries.owasp.org/cheatsheets/Cross-Site_Request_Forgery_Prevention_Cheat_Sheet.html) |
| Après un envoi | Une redirection **303** affiche le résultat en GET : actualiser la page de résultat ne rejoue pas le POST. | [MDN — 303](https://developer.mozilla.org/en-US/docs/Web/HTTP/Reference/Status/303) |
| Requêtes SQL | Passer les valeurs par des paramètres préparés, sans les concaténer au SQL. Les colonnes de tri restent choisies dans une liste autorisée du projet. | [PHP — PDO](https://www.php.net/manual/en/pdo.prepared-statements.php) |
| Contraste | Viser au moins **4,5:1** pour le texte courant. Mesure locale : minimum **5,19:1** sur les onze combinaisons testées. | [W3C — Contrast Minimum](https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html) |

Application : `public/js/list-search.js`, `app/views/_breadcrumbs.twig`,
`app/Middleware/CsrfMiddleware.php`, contrôleurs et modèles.
