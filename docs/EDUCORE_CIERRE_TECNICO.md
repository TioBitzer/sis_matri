# EduCore SaaS — Cierre técnico y guía de sustentación

**Fecha de referencia:** 3 de diciembre de 2026 · **Estado:** versión integrada para evaluación académica, no certificada para producción.

## 1. Objetivo y arquitectura

Sistema web de gestión académica y matrículas multiinstitucional. Centraliza la administración de instituciones, catálogos académicos, matrículas, horarios, asistencias, evaluaciones y reportes. Los portales personales limitan las consultas y escrituras según la institución, el rol y la relación académica autorizada.

```mermaid
flowchart TD
  P[Administrador de plataforma] --> F[React / TypeScript / shadcn-ui]
  A[Administrador institucional] --> F
  T[Docente] --> F
  S[Estudiante] --> F
  F -->|HTTP / JSON / cookies / CSRF| L[API REST Laravel / Sanctum]
  L --> R[Middleware de contexto y permisos]
  R --> D[(Base de datos relacional)]
```

| Componente | Tecnología |
|---|---|
| Backend | PHP 8.2+, Laravel 12, Sanctum 4, Eloquent |
| Frontend | React 19, TypeScript 7, Vite 8, Tailwind 4, shadcn/ui, Base UI, Axios |
| Pruebas | PHPUnit 11.5.56, Playwright, SQLite en memoria/temporal |
| Control de versiones | Git y GitHub, dos repositorios |

## 2. Versiones consolidadas

| Repositorio | Rama | Commit de referencia |
|---|---|---|
| [sis_matri](https://github.com/TioBitzer/sis_matri) | main | `f32190f90bc9979556ace182286cb5888b509c9e` |
| [educore-frontend](https://github.com/TioBitzer/educore-frontend) | main | `6f56bbddf7710d9ff611b89812485587a69bc43c` |

Comparación remota verificada el 3 de diciembre: ambas ramas de desarrollo eran idénticas a sus respectivas ramas main. Los README originales pueden contener instrucciones anteriores; para el frontend de la sustentación se utiliza el repositorio independiente `educore-frontend`, no el prototipo previo ubicado en el backend.

## 3. Ejecutar en desarrollo local

### Requisitos

Git, PHP 8.2 o compatible, Composer, Node.js compatible con Vite 8 (por ejemplo Node 22.12+), npm y extensiones PHP requeridas por Laravel, incluyendo PDO SQLite para las pruebas. Usar una base de desarrollo, no una base real de producción. Los comandos están escritos para Git Bash.

### Instalación nueva del backend

```bash
# En una carpeta nueva; no clonar encima del proyecto existente.
git clone https://github.com/TioBitzer/sis_matri.git
cd sis_matri
composer install
[ -f .env ] || cp .env.example .env
```

Solo para una instalación nueva sin APP_KEY, ejecutar `php artisan key:generate`. Para una base SQLite nueva, crear el archivo sin sobrescribir una existente:

```bash
[ -f database/database.sqlite ] || touch database/database.sqlite
```

Revisar el `.env` antes de migrar. Valores locales de referencia (no reemplazar las demás variables ni una clave existente):

```dotenv
APP_ENV=local
APP_URL=http://localhost:8000
FRONTEND_URL=http://localhost:5173
SANCTUM_STATEFUL_DOMAINS=localhost:5173,localhost:8000
DB_CONNECTION=sqlite
```

Si se elige otra base de datos, ajustar el controlador y las credenciales correspondientes. No cambiar una base existente a SQLite inadvertidamente. Con el destino confirmado:

```bash
php artisan migrate
php artisan serve --host=localhost --port=8000
```

### Instalación nueva del frontend

En otra terminal:

```bash
git clone https://github.com/TioBitzer/educore-frontend.git
cd educore-frontend
npm ci
```

Crear o editar `.env.local` (sin reemplazar otras variables necesarias):

```dotenv
VITE_DATA_MODE=api
VITE_API_BASE_URL=http://localhost:8000
```

La variable `VITE_DATA_MODE=api` es indispensable para abrir el entorno conectado a Laravel; de lo contrario se ejecuta el modo demostrativo. No se necesita una clave de Gemini para utilizar los flujos reales de gestión académica.

```bash
npm run dev
```

Abrir http://localhost:5173. Usar `localhost` de manera consistente en ambos servicios para las cookies de Sanctum.

### Equipo que ya tiene los proyectos instalados

```bash
# Terminal 1
cd ~/sistema-matriculas
git switch main
git pull --ff-only origin main
composer install
# Verificar primero el destino de la base de desarrollo.
php artisan migrate
php artisan serve --host=localhost --port=8000
```

```bash
# Terminal 2
cd ~/OneDrive/Desktop/educore-ai-studio
git switch main
git pull --ff-only origin main
npm ci
npm run dev
```

No regenerar APP_KEY ni sobrescribir `.env` en instalaciones existentes. Si hay cambios locales o divergencias, detenerse y revisarlos; no utilizar `git reset --hard` ni `git push --force`.

## 4. Acceso y permisos

| Perfil | Alcance principal |
|---|---|
| Administrador de plataforma | Resumen global y administración de instituciones, sin acceso académico automático. |
| Administrador institucional | Gestión académica, usuarios/membresías, horarios, asistencias, evaluaciones, políticas y resolución de justificaciones dentro de la institución. |
| Docente | Cursos asignados, horarios, notas y rúbricas autorizadas, bitácoras y solicitudes personales. |
| Estudiante | Cursos, horarios, notas, asistencia, matrícula/historial y solicitudes propias. |
| Registrar | Rol adicional en la API para operaciones de matrícula y consultas autorizadas; no forma parte de los cuatro portales auditados de la sustentación. |

Sanctum utiliza sesión y protección CSRF. El frontend transmite `X-Institution-Id` para operaciones institucionales. Laravel verifica la membresía activa, el rol y las relaciones de los recursos; el encabezado por sí solo no otorga autorización. El acceso de plataforma es un privilegio separado. Las denegaciones de acceso se verificaron en pruebas de navegador y backend.

El archivo `src/views/governanceRouteSnapshot.ts` contiene una referencia generada de rutas protegidas (129 entradas de roles institucionales y 5 de plataforma en el commit indicado). La fuente de autoridad es el backend, no el menú ni esta matriz. Para consultar las rutas vigentes:

```bash
php artisan route:list --path=api
```

### Cuentas del entorno DEMO existente

| Perfil | Correo local de demostración |
|---|---|
| Plataforma | plataforma@demo.test |
| Institucional | admin@demo.test |
| Docente | docente.portales@demo.test |
| Estudiante | estudiante.portales@demo.test |

Seleccionar DEMO-001 para los tres perfiles institucionales. En plataforma, abrir la consola global sin seleccionar institución. Las contraseñas se gestionan localmente y no deben incluirse en Git, documentos ni capturas. Estas cuentas corresponden a la base DEMO preparada en el equipo original; no aparecen automáticamente tras clonar. El `DatabaseSeeder` actual no reproduce por sí solo el conjunto DEMO. V16 genera sus propias cuentas y datos aislados para sus pruebas, no para uso permanente.

## 5. Módulos y reglas destacadas

- Instituciones, campus, usuarios, membresías y separación de contexto.
- Programas, planes, niveles, asignaturas, mallas, periodos, ofertas y matrículas.
- Horarios, sesiones, asistencia docente y estudiantil, justificaciones y reportes.
- Evaluaciones con ponderaciones, rúbricas, notas y cierre de actas. Las actas cerradas protegen los resultados históricos.
- Docentes: edición de notas de cursos asignados, registro de bitácoras de sesiones completadas y solicitudes personales. Las rúbricas son calculadas por Laravel.
- Estudiantes: consulta de información propia y solicitud de justificaciones. La resolución corresponde al administrador autorizado.
- Políticas institucionales: nota mínima y asistencia mínima como valores para nuevos esquemas, sin modificar retroactivamente las reglas existentes.
- Optimización: módulos diferidos por pantalla con React.lazy y Suspense; controles de acceso siguen en Laravel.

## 6. Evidencia de calidad

Resultados informados por el equipo durante el 3 de diciembre de 2026:

| Verificación | Resultado |
|---|---:|
| PHPUnit completo | 1 181 pruebas aprobadas / 5 015 aserciones |
| Playwright, navegación (V11 + V12) | 53/53 comprobaciones acumuladas |
| Comprobaciones adicionales | 10/10 |
| Escritura y persistencia (V16) | 9/9 |
| Roles principales auditados | 4/4 |
| TypeScript (`tsc --noEmit`) y Vite | Aprobados |
| JS principal, referencia monolítica previa | 783,06 kB |
| JS principal, compilación optimizada | 387,53 kB (128,49 kB gzip) |
| Reducción comparativa de archivo principal | 50,51 % |

La comparación de tamaño utiliza compilaciones registradas en distintas etapas y no equivale a reducción del tráfico total ni a una medición de tiempo de carga real. La auditoría V11 aprobó 51 comprobaciones y V12 resolvió las dos restantes. V16 verificó escrituras con dos instituciones ficticias, cuentas de prueba, SQLite temporal y servidores aislados; también comprobó persistencia directa y responsables registrados. No se modificó la base habitual según la salida de V16. Estos resultados no constituyen cobertura exhaustiva de cada operación ni certificación de seguridad.

### Repetir las pruebas

```bash
# Backend (comprobar phpunit.xml y que use base de pruebas)
php vendor/bin/phpunit
```

```bash
# Frontend
npm run lint && npm run build
# Instalación de Playwright si todavía no existe
npm install --prefix "$HOME/.educore-qa" playwright
"$HOME/.educore-qa/node_modules/.bin/playwright" install chromium
# Navegación: servidores habituales levantados, cuentas DEMO preparadas
node testear-educore-v12.cjs
# Escrituras aisladas: usa backend instalado; crea su propia base y servidores
node auditar-escrituras-educore-v16.cjs "$HOME/sistema-matriculas"
```

Guardar los informes locales `reporte-educore-qa-v12.txt` y `reporte-educore-qa-v16-escrituras.txt` como evidencia académica después de revisar que no contengan datos sensibles. No publicar contraseñas, `.env`, bases de datos ni respaldos de prueba.

## 7. Guion breve de demostración

1. Iniciar sesión en plataforma: mostrar indicadores y gestión global de instituciones, sin acceder al contexto académico.
2. Ingresar como administrador institucional en DEMO-001: mostrar mallas, matrículas, horarios, sesiones, asistencia y evaluaciones.
3. Ingresar como docente: abrir Base de Datos I, mostrar libro de notas y bitácora; explicar las restricciones por asignación.
4. Ingresar como estudiante: mostrar cursos, horario, notas, asistencia e historial propios, además de las solicitudes personales.
5. Mostrar los resultados de PHPUnit y Playwright; explicar la prueba de aislamiento con dos instituciones y persistencia SQLite temporal.
6. Cerrar con la separación de módulos y la reducción del archivo JavaScript principal.

Usar datos DEMO. Si se desea mostrar escrituras en vivo, preparar registros específicos de prueba o ejecutar V16; no modificar calificaciones reales ni resolver solicitudes reales para una demostración.

## 8. Límites y trabajo posterior

El alcance académico implementado está integrado y las pruebas informadas pasaron. Antes de producción faltan, entre otros, despliegue HTTPS, configuración segura de sesiones y secretos, backups con prueba de restauración, observabilidad, pruebas de carga, revisión de accesibilidad y seguridad, y verificación del motor de base de datos de destino. No se ha certificado un entorno productivo. Funciones avanzadas no incluidas en el alcance actual: firma digital de actas, adjuntos de justificación, reglas globales de tardanza/redondeo, auditoría universal de todos los cambios y carga masiva de notas. No afirmar que estas funciones existen en la sustentación.

## 9. Referencias de código

- [Dependencias del backend](https://github.com/TioBitzer/sis_matri/blob/f32190f90bc9979556ace182286cb5888b509c9e/composer.json) y [configuración local de ejemplo](https://github.com/TioBitzer/sis_matri/blob/f32190f90bc9979556ace182286cb5888b509c9e/.env.example).
- [Rutas de la API](https://github.com/TioBitzer/sis_matri/blob/f32190f90bc9979556ace182286cb5888b509c9e/routes/api.php).
- [Dependencias frontend](https://github.com/TioBitzer/educore-frontend/blob/6f56bbddf7710d9ff611b89812485587a69bc43c/package.json) y [selección de modo API](https://github.com/TioBitzer/educore-frontend/blob/6f56bbddf7710d9ff611b89812485587a69bc43c/src/App.tsx).
- [Matriz de permisos](https://github.com/TioBitzer/educore-frontend/blob/6f56bbddf7710d9ff611b89812485587a69bc43c/src/views/governanceRouteSnapshot.ts).
- [Playwright V12](https://github.com/TioBitzer/educore-frontend/blob/6f56bbddf7710d9ff611b89812485587a69bc43c/testear-educore-v12.cjs) y [auditoría aislada V16](https://github.com/TioBitzer/educore-frontend/blob/6f56bbddf7710d9ff611b89812485587a69bc43c/auditar-escrituras-educore-v16.cjs).
