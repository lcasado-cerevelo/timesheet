# Video de demostración (Cerevelo Timesheet)

Material para regrabar el video por roles y ponerle el audio. No se guardan las grabaciones (pesan ~50 MB y se regeneran).

- `script.json`: el texto de cada escena de cada tramo (apertura, 7 roles, cierre).
- `clips.json` y `guion-audio.md`: los 68 clips del audio con su tiempo del borrador. El guion trae también el texto corrido por tramo.
- `lib.js`: ayudas de grabación con Playwright (cursor visible, movimientos suaves, línea de tiempo de escenas). Si existe `durations.json`, cada escena dura lo que dura su audio real (+0,7 s); si no, se estima por palabras.
- `segs.js` y `seg1.js`: los guiones de cada tramo (qué pantalla se toca y en qué orden).
- `prep-owner-week.php`: prepara en la base de la demo una hoja del consultor con dos proyectos, para el tramo del aprobador interno (se corre con `php artisan tinker`).

## Cómo se regraba
1. Una copia local del proyecto con la demo sembrada (`php artisan tiempo:demo --fresh`, `DEMO_MODE=true`) y servida en `http://127.0.0.1:8099` (`php artisan serve --port=8099`).
2. `DEMO_PASSWORD=<la contraseña de la demo>` en el entorno (no está en el repositorio).
3. Con el audio hecho, medir cada clip y guardar `durations.json` (`{"<tramo>/<escena>": segundos}`), regrabar cada tramo con `segs.js` y unir con ffmpeg poniendo cada audio en su inicio.

## Estado
Borrador sin audio hecho (9:48). Pendiente: audio con Google Text-to-Speech (68 clips, misma voz en español), regrabar con esos tiempos y unir. Dos detalles de idioma del producto que se anotaron al grabar no quedaron identificados: revisar de nuevo al regrabar.
