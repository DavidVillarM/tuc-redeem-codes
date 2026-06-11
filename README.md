# TuCursillo - Redeem Codes for LearnDash Groups

Plugin de WordPress para generar y canjear códigos que inscriben usuarios en grupos de LearnDash (uso único o multi-uso).

## Características

- Generación de lotes de códigos con prefijo, longitud y fecha de expiración configurables
- Códigos de un solo uso o multi-uso (por ejemplo, un código para 500 alumnos)
- Panel de administración para crear lotes y exportar CSV
- Shortcode `[tuc_redeem_code]` para la página de canje
- Registro de canjes, errores y reintentos
- Canje atómico con protección contra concurrencia

## Requisitos

- WordPress
- LearnDash (con `ld_update_group_access`)

## Instalación

1. Copiá `tuc-redeem-codes.php` a `wp-content/plugins/tuc-redeem-codes/`
2. Activá el plugin desde el panel de WordPress
3. En **TuCursillo Codes**, generá un lote indicando el ID del grupo de LearnDash
4. Creá una página (por ejemplo `/canjear`) con el shortcode:

```
[tuc_redeem_code]
```

## Versión

1.1.1
