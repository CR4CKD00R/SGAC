// app.js — Comportamiento general del sistema.
// Salir: abre el diálogo propio de cierre de sesión.
// Ojo para ver la clave escrita en los formularios.
// Menú por secciones: abre y cierra cada grupo con su flecha.
// Botón de la barra superior: muestra u oculta el menú lateral.
// Cronómetro del bloqueo: descuenta los segundos en el login.
document.addEventListener('DOMContentLoaded', function () {
    // Posición de la página: al enviar un formulario o pulsar
    // un enlace que recarga la misma página, se vuelve al mismo
    // sitio en vez de al inicio. Se guarda antes de salir y se
    // restaura al cargar solo si la página es la misma; con un
    // ancla (#...) manda el ancla y no se restaura. Después de
    // restaurar (o de decidir no hacerlo) se borra lo guardado,
    // para que un acceso nuevo no salte a una posición vieja.
    // El envío por formulario manda aunque la URL cambie (la
    // redirección tras guardar); el enlace solo si sigue en la
    // misma vista. Va antes que el resto, para que el ancla del
    // formulario de horario (#form-horario) siga mandando.
    var CLAVE_POS = 'sgac-pos';
    var posGuardada = null;
    try {
        posGuardada = JSON.parse(sessionStorage.getItem(CLAVE_POS) || 'null');
    } catch (e) {
        posGuardada = null;
    }
    if (window.location.hash === '' && posGuardada && typeof posGuardada.y === 'number') {
        var mismaUrl = posGuardada.url === window.location.href.split('#')[0];
        var mismoModulo = posGuardada.ruta === window.location.pathname;
        var accionDe = function (url) {
            var q = (url.split('?')[1] || '').split('#')[0];
            return new URLSearchParams(q).get('accion') || '';
        };
        var mismaVista = accionDe(posGuardada.url) === accionDe(window.location.href);
        if (mismaUrl || (mismoModulo && (posGuardada.via === 'form' || mismaVista))) {
            window.scrollTo(0, posGuardada.y);
        }
    }
    if (posGuardada) {
        try { sessionStorage.removeItem(CLAVE_POS); } catch (e) {}
    }

    // Salir: abre el diálogo propio de cierre de sesión en
    // vez del diálogo nativo del navegador. Cancelar cierra
    // el diálogo y mantiene la sesión; Salir va a logout.php.
    var salir = document.getElementById('enlace-salir');
    var modalSalir = document.getElementById('modal-salir');
    if (salir && modalSalir && typeof bootstrap !== 'undefined') {
        salir.addEventListener('click', function (e) {
            e.preventDefault();
            new bootstrap.Modal(modalSalir).show();
        });
    }

    // Filtros con envío automático: al cambiar un desplegable
    // se envía el formulario. Los manejadores en línea no
    // funcionan con la CSP del sistema (script-src 'self'
    // bloquea los atributos onchange/onsubmit), por eso el
    // envío va aquí, en el archivo externo. En Notas, al
    // cambiar de sección se limpia la asignatura para no
    // arrastrar la de la sección anterior; el servidor
    // repuebla las asignaturas cuando llega seccion en la URL.
    var filtrosAuto = document.querySelectorAll('form.filtro-auto');
    filtrosAuto.forEach(function (formulario) {
        var selects = formulario.querySelectorAll('select');
        selects.forEach(function (sel) {
            sel.addEventListener('change', function () {
                if (formulario.id === 'filtro-notas' && sel.id === 'seccion') {
                    var asig = document.getElementById('asignatura');
                    if (asig) {
                        asig.value = '';
                    }
                }
                formulario.submit();
            });
        });
        // Las fechas también envían el filtro al cambiar.
        var fechas = formulario.querySelectorAll('input[type="date"]');
        fechas.forEach(function (campo) {
            campo.addEventListener('change', function () {
                formulario.submit();
            });
        });
    });

    // Guía de horarios: las pestañas Por docente y Por
    // sección cambian la vista sin recargar; los selectores
    // de cada vista recargan la guía con sus datos.
    var pestanasGuia = document.querySelectorAll('.guia-tab');
    var panelDocente = document.getElementById('guia-panel-docente');
    var panelSeccion = document.getElementById('guia-panel-seccion');
    if (pestanasGuia.length > 0 && panelDocente && panelSeccion) {
        pestanasGuia.forEach(function (pestana) {
            pestana.addEventListener('click', function () {
                pestanasGuia.forEach(function (p) { p.classList.remove('activo'); });
                pestana.classList.add('activo');
                var vista = pestana.dataset.vista;
                panelDocente.hidden = vista !== 'docente';
                panelSeccion.hidden = vista !== 'seccion';
            });
        });
    }

    // Formulario de horario anclado: al abrirlo (nuevo o
    // editar) la página baja directo al formulario.
    var formHorario = document.getElementById('form-horario');
    if (formHorario) {
        formHorario.scrollIntoView();
    }

    // Horario: el desplegable de docente se colorea según el
    // día y las horas elegidos. Cada opción trae sus huecos
    // ocupados (data-ocupado); sin día ni horas, neutro.
    var selDocenteHor = document.getElementById('id_personal_hor');
    var selDiaHor = document.getElementById('dia');
    var inpInicioHor = document.getElementById('hora_inicio');
    var inpFinHor = document.getElementById('hora_fin');
    var etiquetaDocenteHor = document.getElementById('etiqueta-docente-hor');
    if (selDocenteHor && selDiaHor && inpInicioHor && inpFinHor) {
        var colorearDocentes = function () {
            var dia = selDiaHor.value;
            var inicio = inpInicioHor.value;
            var fin = inpFinHor.value;
            var completo = dia !== '' && inicio !== '' && fin !== '' && fin > inicio;
            if (etiquetaDocenteHor) {
                etiquetaDocenteHor.textContent = completo ? 'Docente — ' + dia + ' ' + inicio + '–' + fin : 'Docente';
            }
            var opciones = selDocenteHor.querySelectorAll('option[value]:not([value=""])');
            opciones.forEach(function (opcion) {
                var nombre = opcion.dataset.nombre || opcion.textContent;
                opcion.classList.remove('ocupado', 'libre');
                if (!completo) {
                    opcion.textContent = nombre;
                    return;
                }
                var huecos = [];
                try {
                    huecos = JSON.parse(opcion.dataset.ocupado || '[]');
                } catch (e) {
                    huecos = [];
                }
                var choque = null;
                huecos.forEach(function (h) {
                    if (h.dia === dia && inicio < h.fin && fin > h.inicio) {
                        choque = h;
                    }
                });
                if (choque) {
                    opcion.classList.add('ocupado');
                    opcion.textContent = nombre + ' — Ocupado · ' + choque.curso + ' ' + choque.seccion;
                } else {
                    opcion.classList.add('libre');
                    opcion.textContent = nombre + ' — Libre';
                }
            });
        };
        [selDiaHor, inpInicioHor, inpFinHor].forEach(function (campo) {
            campo.addEventListener('change', colorearDocentes);
        });
        colorearDocentes();
    }

    // Horario: las horas van dentro del turno de la sección
    // elegida (Mañana 08:00–13:00, Tarde 13:30–18:30). El
    // servidor lo vuelve a comprobar al guardar.
    var selSeccionHor = document.getElementById('id_seccion_hor');
    if (selSeccionHor && inpInicioHor && inpFinHor) {
        var aplicarTurno = function () {
            var elegida = selSeccionHor.options[selSeccionHor.selectedIndex];
            var turno = elegida ? (elegida.dataset.turno || '') : '';
            var limites = turno === 'Tarde' ? ['13:30', '18:30'] : ['08:00', '13:00'];
            inpInicioHor.min = limites[0];
            inpInicioHor.max = limites[1];
            inpFinHor.min = limites[0];
            inpFinHor.max = limites[1];
        };
        selSeccionHor.addEventListener('change', aplicarTurno);
        aplicarTurno();
    }

    // Confirmar antes de eliminar: el diálogo propio del
    // sistema, como el de Salir, no el diálogo nativo del
    // navegador. Cancelar cierra el diálogo y no envía nada;
    // Aceptar envía el formulario que lo abrió. El envío
    // programado (form.submit) no dispara el evento submit,
    // pero sí el beforeunload, y ahí se guarda la posición
    // de la página como en los demás envíos.
    var modalConfirmar = document.getElementById('modal-confirmar');
    var mensajeConfirmar = document.getElementById('modal-confirmar-mensaje');
    var aceptarConfirmar = document.getElementById('modal-confirmar-aceptar');
    var formaPendiente = null;
    var instanciaConfirmar = null;
    if (modalConfirmar && mensajeConfirmar && aceptarConfirmar && typeof bootstrap !== 'undefined') {
        var formasConfirmar = document.querySelectorAll('form.form-confirmar');
        formasConfirmar.forEach(function (forma) {
            forma.addEventListener('submit', function (e) {
                e.preventDefault();
                formaPendiente = forma;
                mensajeConfirmar.textContent = forma.dataset.mensaje || '¿Seguro?';
                instanciaConfirmar = new bootstrap.Modal(modalConfirmar);
                instanciaConfirmar.show();
            });
        });
        aceptarConfirmar.addEventListener('click', function () {
            if (formaPendiente) {
                var forma = formaPendiente;
                formaPendiente = null;
                if (instanciaConfirmar) {
                    instanciaConfirmar.hide();
                }
                forma.submit();
            }
        });
    }

    // Habilitación: no habilitar exige el motivo.
    var btnNoHabilitar = document.getElementById('btn-no-habilitar');
    var motivoHabilitacion = document.getElementById('motivo');
    if (btnNoHabilitar && motivoHabilitacion) {
        btnNoHabilitar.addEventListener('click', function (e) {
            if (motivoHabilitacion.value.trim() === '') {
                e.preventDefault();
                window.alert('El motivo es obligatorio cuando la matrícula no se habilita.');
                motivoHabilitacion.focus();
            }
        });
    }

    // Cerrar notas: abre el diálogo propio de confirmación en
    // vez del diálogo nativo del navegador. Cancelar cierra el
    // diálogo y no cierra las notas; confirmar envía el formulario.
    var formCerrarNotas = document.getElementById('form-cerrar-notas');
    var modalCerrarNotas = document.getElementById('modal-cerrar-notas');
    var confirmarCerrarNotas = document.getElementById('confirmar-cerrar-notas');
    if (formCerrarNotas && modalCerrarNotas && typeof bootstrap !== 'undefined') {
        formCerrarNotas.addEventListener('submit', function (e) {
            e.preventDefault();
            new bootstrap.Modal(modalCerrarNotas).show();
        });
    }
    if (confirmarCerrarNotas && formCerrarNotas) {
        confirmarCerrarNotas.addEventListener('click', function () {
            formCerrarNotas.submit();
        });
    }

    // Ojo para ver la clave escrita.
    var ojos = document.querySelectorAll('.ver-clave');
    ojos.forEach(function (ojo) {
        ojo.addEventListener('click', function () {
            var campo = document.getElementById(ojo.dataset.objetivo);
            if (!campo) {
                return;
            }
            var ver = campo.type === 'password';
            campo.type = ver ? 'text' : 'password';
            ojo.textContent = ver ? '🙈' : '👁';
            ojo.title = ver ? 'Ocultar clave' : 'Mostrar clave';
            campo.focus();
        });
    });

    // Menú por secciones: abre y cierra cada grupo con su flecha.
    // Solo los botones de grupo: el enlace directo Dashboard
    // también lleva la clase grupo-titulo, pero no es un grupo
    // y su clic solo navega; antes se le enganchaba el mismo
    // manejador y hacía toggle sobre el menú entero.
    var titulos = document.querySelectorAll('.grupo-menu > .grupo-titulo');
    titulos.forEach(function (titulo) {
        titulo.addEventListener('click', function () {
            var grupo = titulo.parentElement;
            grupo.classList.toggle('cerrado');
            grupo.classList.toggle('abierto');
        });
    });

    // Botón de la barra superior: muestra u oculta el menú lateral.
    // Cada página carga con el menú oculto (clase en el body).
    var botonMenu = document.getElementById('boton-menu');
    if (botonMenu) {
        botonMenu.addEventListener('click', function () {
            document.body.classList.toggle('menu-oculto');
        });
    }

    // Acceso: el desplegable de perfil es la única fuente de
    // verdad del rol; las pastillas solo lo reflejan. Antes
    // había dos estados (pastilla marcada y valor del
    // desplegable) que podían quedar distintos y el rol enviado
    // no era el que se veía seleccionado.
    var chips = document.querySelectorAll('.login-chip');
    var selectorRol = document.getElementById('rol');
    var formLogin = document.getElementById('form-login');
    if (chips.length > 0 && selectorRol) {
        var marcarChip = function (valor) {
            chips.forEach(function (chip) {
                chip.classList.toggle('activo', chip.dataset.rol === valor);
            });
        };
        // La pastilla fija el rol en el desplegable y avisa
        // con un cambio real, para que todo lo que escucha el
        // desplegable vea el mismo valor.
        chips.forEach(function (chip) {
            chip.addEventListener('click', function () {
                selectorRol.value = chip.dataset.rol;
                selectorRol.dispatchEvent(new Event('change', { bubbles: true }));
                var usuario = document.getElementById('usuario');
                if (usuario) {
                    usuario.focus();
                }
            });
        });
        selectorRol.addEventListener('change', function () {
            marcarChip(selectorRol.value);
        });
        // Al enviar, el rol que viaja es el del desplegable,
        // que es el que se ve seleccionado. Si por algún motivo
        // quedó vacío pero hay una pastilla marcada, se toma el
        // de la pastilla.
        if (formLogin) {
            formLogin.addEventListener('submit', function () {
                if (selectorRol.value === '') {
                    var activa = document.querySelector('.login-chip.activo');
                    if (activa) {
                        selectorRol.value = activa.dataset.rol;
                    }
                }
            });
        }
        marcarChip(selectorRol.value);
    }

    // Imprimir: los botones de boleta, constancia y reportes
    // imprimen desde aquí; el manejador en línea no funciona
    // con la CSP del sistema (script-src 'self').
    var botonesImprimir = document.querySelectorAll('.boton-imprimir');
    botonesImprimir.forEach(function (boton) {
        boton.addEventListener('click', function () {
            window.print();
        });
    });

    // Solicitar matrícula: la sección se filtra por el grado
    // elegido. Cada opción lleva su grado (data-grado); al
    // cambiar el grado solo quedan visibles las secciones de
    // ese grado y, si la elegida ya no corresponde, se limpia.
    // El servidor rechaza además una sección de otro grado.
    var gradoSolicitud = document.getElementById('id_grado');
    var seccionSolicitud = document.getElementById('id_seccion');
    if (gradoSolicitud && seccionSolicitud) {
        var filtrarSecciones = function () {
            var grado = gradoSolicitud.value;
            var opciones = seccionSolicitud.querySelectorAll('option');
            opciones.forEach(function (opcion) {
                var sinGrado = opcion.value === '';
                var corresponde = sinGrado || opcion.dataset.grado === grado;
                opcion.hidden = !corresponde;
                opcion.disabled = !corresponde;
            });
            var elegida = seccionSolicitud.options[seccionSolicitud.selectedIndex];
            if (elegida && elegida.hidden) {
                seccionSolicitud.value = '';
            }
        };
        gradoSolicitud.addEventListener('change', filtrarSecciones);
        filtrarSecciones();
    }

    // Usuarios: el selector de docente vinculado solo se muestra
    // cuando el rol elegido es Docente; el documento del
    // personal se oculta en ese caso.
    var rolUsuario = document.getElementById('rol');
    var bloqueDocente = document.getElementById('bloque-docente');
    var bloqueDocPersonal = document.getElementById('bloque-doc-personal');
    if (rolUsuario && bloqueDocente) {
        var actualizarBloqueDocente = function () {
            var esDocente = rolUsuario.value === 'docente';
            bloqueDocente.style.display = esDocente ? '' : 'none';
            if (bloqueDocPersonal) {
                bloqueDocPersonal.style.display = esDocente ? 'none' : '';
            }
        };
        rolUsuario.addEventListener('change', actualizarBloqueDocente);
        actualizarBloqueDocente();
    }

    // Guardar la posición antes de salir de la página. Va al
    // final para que los manejadores de confirmación ya estén
    // registrados: si el usuario cancela (confirmación o
    // diálogo propio), el envío queda prevenido y no se guarda
    // nada; solo se guarda cuando el envío sigue adelante. El
    // envío programado tras confirmar un diálogo (form.submit)
    // no dispara el evento submit, pero sí el beforeunload, y
    // ahí se guarda como enlace. Si un formulario ya guardó,
    // el beforeunload no lo pisa.
    var guardarPos = function (via) {
        try {
            sessionStorage.setItem(CLAVE_POS, JSON.stringify({
                url: window.location.href.split('#')[0],
                ruta: window.location.pathname,
                via: via,
                y: window.scrollY || 0
            }));
        } catch (e) {}
    };
    var envioFormulario = false;
    document.querySelectorAll('form').forEach(function (forma) {
        forma.addEventListener('submit', function (e) {
            if (e.defaultPrevented) {
                return;
            }
            envioFormulario = true;
            guardarPos('form');
        });
    });
    window.addEventListener('beforeunload', function () {
        if (envioFormulario) {
            return;
        }
        guardarPos('link');
    });

    // Cronómetro del bloqueo de inicio de sesión: lee los
    // segundos del atributo data-segundos del span
    // #cuenta-regresiva y descuenta uno por segundo. Al llegar
    // a 0 recarga la página para que se pueda intentar de nuevo.
    var cuentaRegresiva = document.getElementById('cuenta-regresiva');
    if (cuentaRegresiva) {
        var segundosRestantes = parseInt(cuentaRegresiva.getAttribute('data-segundos'), 10);
        if (!isNaN(segundosRestantes) && segundosRestantes > 0) {
            var formatoCuenta = function (s) {
                var m = Math.floor(s / 60);
                var r = s % 60;
                return m + ':' + (r < 10 ? '0' : '') + r;
            };
            cuentaRegresiva.textContent = formatoCuenta(segundosRestantes);
            var intervaloCuenta = setInterval(function () {
                segundosRestantes--;
                if (segundosRestantes <= 0) {
                    clearInterval(intervaloCuenta);
                    window.location.href = window.location.pathname;
                    return;
                }
                cuentaRegresiva.textContent = formatoCuenta(segundosRestantes);
            }, 1000);
        }
    }
});
