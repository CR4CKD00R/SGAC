# SGAC — Sistema de Gestión Académica

Sistema web de matrículas y registros académicos para la I.E. N.º 001 "José Lishner Tudela", Tumbes.

## Qué hace

- Gestión de usuarios y acceso por roles (Director, Secretaría General, Administrativo, Docente, Apoderado y Estudiante).
- Matrícula con control de vacantes y matrícula única por estudiante y año.
- Validación y habilitación académica por Secretaría.
- Registro de notas bajo la escala del CNEB (AD, A, B, C) con conclusiones descriptivas.
- Control diario de asistencia con alerta al superar el 30 % de faltas.
- Boletas, constancias y reportes institucionales (consolidado, historial, orden de mérito y nómina).
- Consulta para el apoderado y el estudiante: hijos, notas, asistencia, horario y solicitud de matrícula.

## Tecnología

PHP 8.5 y MySQL (MariaDB), Bootstrap 5, sin dependencias externas.

## Instalación

1. Crear la base de datos e importar `sql/sgac_instalacion_completa.sql`.
2. Configurar la conexión en `config/database.php`.
3. Copiar el proyecto en el servidor web (en local: `htdocs/academico/`) y abrir `http://localhost/academico/`.
4. Crear la cuenta del director con `setup/crear_admin.php`.

## Estructura

- `config/` — configuración y conexión a la base de datos.
- `includes/` — autenticación, permisos y cabecera/pie.
- `modulos/` — los módulos del sistema (matrículas, notas, asistencia, reportes...).
- `sql/` — instalación completa de la base de datos.
- `docs/` — documentación y diagramas del sistema.

## Metodología

Programación Extrema (XP): 15 historias de usuario en 5 iteraciones de dos semanas.
