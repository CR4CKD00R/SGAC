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

### Tiempos: las 5 iteraciones

Duración total del proyecto: 10 semanas, del 06 de septiembre al 14 de noviembre de 2026.

| Iteración | Fechas | Historias | Entregable |
| --- | --- | --- | --- |
| 1 | 06 sep – 19 sep 2026 | HU-01 a HU-03 | Módulo de Seguridad: usuarios, roles y vinculación de apoderados |
| 2 | 20 sep – 03 oct 2026 | HU-04 a HU-07 | Módulo de Matrícula: registro, consulta y habilitación académica, con el disparador de matrícula única por año |
| 3 | 04 oct – 17 oct 2026 | HU-08 y HU-09 | Módulo de Evaluaciones CNEB: registro de notas (AD, A, B, C) con conclusiones descriptivas |
| 4 | 18 oct – 31 oct 2026 | HU-10 y HU-11 | Módulo de Asistencia: registro diario y alerta al superar el 30 % de faltas |
| 5 | 01 nov – 14 nov 2026 | HU-12 a HU-15 | Módulo de Reportes: boletas y constancias imprimibles y reportes institucionales |

## Tablero del proyecto (Jira)

La planificación y el seguimiento del trabajo se llevaron en Jira, con las historias, sus subtareas y los 5 sprints, uno por cada iteración:

- [Resumen del proyecto SGAC en Jira](https://ernestoancajima-49.atlassian.net/jira/software/projects/SGAC/summary)
- [Backlog y sprints del proyecto](https://ernestoancajima-49.atlassian.net/jira/software/projects/SGAC/boards/3/backlog)

El tablero es del equipo y para verlo se necesita tener acceso al sitio de Atlassian del grupo.

## Documentación

- [Informe completo del proyecto (PDF)](docs/PROYECTO-SGAC-2026.pdf)
- [Diagrama Global](docs/diagramas/Diagrama%20Global.png)
- [Diagrama de Casos de Uso del Negocio](docs/diagramas/Diagrama%20de%20Casos%20de%20Uso%20del%20Negocio.png)
- [Diagrama E-R](docs/diagramas/Diagrama%20E-R.svg)
- [Modelo Relacional](docs/diagramas/Modelo%20Relacional.png)
- [Diagrama de Requerimientos y demás diagramas](docs/diagramas)
- [Usuarios de prueba](docs/usuarios_prueba_sgac.txt)

## Equipo

Grupo 2, unidad didáctica Metodologías de Desarrollo de Software, IESP "Cap. FAP José Abelardo Quiñones", docente Ing. Luis Castillo Boggio:

- Franklin Jhampier Peña Calderón
- Ernesto Benito Ancajima Yacila
- Josué David Chinguel Cipriano
- Rafael Enrique Callirgos Izquierdo
