<?php
/**
 * Envío directo de formularios web (Contacto, Postventa e Inversionistas)
 * Prioriza envío SMTP autenticado (evita descarte por auto-spoofing en mismo dominio)
 * Formato HTML corporativo Inmobiliaria Iandes.
 */

error_reporting(0);
@ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');

$DESTINO_CONTACTO  = 'contacto@iandes.cl';
$DESTINO_POSTVENTA = 'postventa@iandes.cl';
$REMITENTE         = 'contacto@iandes.cl';
$SMTP_PASS         = 'Ventas2026';

function salidaJson($ok, $mensajeError = '', $metodoUsado = '')
{
    $res = array(
        'ok'    => (bool)$ok,
        'error' => $mensajeError
    );
    if ($metodoUsado !== '') {
        $res['metodo'] = $metodoUsado;
    }
    echo json_encode($res);
    exit;
}

// Modo diagnóstico rápido en navegador: https://iandes.cl/api-contacto.php?diag=1
if (isset($_GET['diag']) && $_GET['diag'] === '1') {
    $info = array(
        'php'          => phpversion(),
        'destino_c'    => $DESTINO_CONTACTO,
        'destino_p'    => $DESTINO_POSTVENTA,
        'remitente'    => $REMITENTE,
        'mx_iandes_cl' => array(),
        'smtp_test'    => array()
    );
    if (function_exists('getmxrr')) {
        $mxHosts = array();
        @getmxrr('iandes.cl', $mxHosts);
        $info['mx_iandes_cl'] = $mxHosts;
    }
    $ctx = stream_context_create(array(
        'ssl' => array(
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'allow_self_signed' => true
        )
    ));
    foreach (array('ssl://localhost:465', 'ssl://mail.iandes.cl:465', 'tcp://localhost:587') as $ep) {
        $fp = @stream_socket_client($ep, $errno, $errstr, 4, STREAM_CLIENT_CONNECT, $ctx);
        if ($fp) {
            stream_set_timeout($fp, 4);
            $saludo = '';
            while ($l = @fgets($fp, 515)) {
                $saludo .= $l;
                if (isset($l[3]) && $l[3] === ' ') {
                    break;
                }
            }
            @fwrite($fp, "EHLO iandes.cl\r\n");
            while ($l = @fgets($fp, 515)) {
                if (isset($l[3]) && $l[3] === ' ') {
                    break;
                }
            }
            @fwrite($fp, "AUTH LOGIN\r\n");
            @fgets($fp, 515);
            @fwrite($fp, base64_encode($REMITENTE) . "\r\n");
            @fgets($fp, 515);
            @fwrite($fp, base64_encode($SMTP_PASS) . "\r\n");
            $auth = trim((string)@fgets($fp, 515));
            @fwrite($fp, "QUIT\r\n");
            @fclose($fp);
            $info['smtp_test'][$ep] = array('conectado' => true, 'auth' => $auth);
        } else {
            $info['smtp_test'][$ep] = array('conectado' => false, 'error' => "$errstr ($errno)");
        }
    }
    echo json_encode($info);
    exit;
}

// Aceptar datos por POST (urlencoded / form-data / JSON) o por GET (_enviar=1)
$datos = $_POST;
if (empty($datos)) {
    $raw = @file_get_contents('php://input');
    if (!empty($raw)) {
        $json = @json_decode($raw, true);
        if (is_array($json)) {
            $datos = $json;
        } else {
            @parse_str($raw, $datos);
        }
    }
}
if (empty($datos) && !empty($_GET)) {
    $datos = $_GET;
}

if (empty($datos)) {
    salidaJson(false, 'No se recibieron datos del formulario.');
}

// Filtro anti-spam (Honeypot)
if (!empty($datos['website'])) {
    salidaJson(true);
}

// Limpieza de campos
$tipo           = isset($datos['tipo_formulario']) ? trim(strip_tags((string)$datos['tipo_formulario'])) : 'contacto';
$nombre         = isset($datos['nombre']) ? trim(strip_tags((string)$datos['nombre'])) : '';
$email          = isset($datos['email']) ? trim(strip_tags((string)$datos['email'])) : '';
$telefono       = isset($datos['telefono']) ? trim(strip_tags((string)$datos['telefono'])) : '';
$mensaje        = isset($datos['mensaje']) ? trim(strip_tags((string)$datos['mensaje'])) : '';
$proyecto       = isset($datos['proyecto']) ? trim(strip_tags((string)$datos['proyecto'])) : '';
$rut            = isset($datos['rut']) ? trim(strip_tags((string)$datos['rut'])) : '';
$depto          = isset($datos['depto']) ? trim(strip_tags((string)$datos['depto'])) : '';
$categoria      = isset($datos['categoria']) ? trim(strip_tags((string)$datos['categoria'])) : '';
$montoInversion = isset($datos['monto_inversion']) ? trim(strip_tags((string)$datos['monto_inversion'])) : '';
$renta          = isset($datos['renta']) ? trim(strip_tags((string)$datos['renta'])) : '';

$nombre = str_replace(array("\r", "\n"), ' ', $nombre);
$email  = str_replace(array("\r", "\n"), '', $email);

if ($nombre === '' || $email === '' || $telefono === '') {
    salidaJson(false, 'Por favor completa nombre, correo y teléfono.');
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    salidaJson(false, 'El correo electrónico ingresado no es válido.');
}

// Determinar destinatario según el tipo de formulario
$DESTINO = ($tipo === 'postventa' || $proyecto === 'postventa') ? $DESTINO_POSTVENTA : $DESTINO_CONTACTO;

// Nombres legibles de proyectos y categorías
$proyectosMap = array(
    'andes-macul'      => 'Andes Macul (Macul)',
    'andes-nunoa'      => 'Andes Ñuñoa (Ñuñoa)',
    'camino-villa'     => 'Camino de la Villa (Lo Barnechea)',
    'altos-santa-cruz' => 'Altos de Santa Cruz (Santa Cruz)',
    'work-plaza'       => 'Work Plaza (Lo Barnechea)',
    'postventa'        => 'Requerimiento de Postventa',
    'general'          => 'Consulta General'
);
$proyectoNombre = isset($proyectosMap[$proyecto]) ? $proyectosMap[$proyecto] : ($proyecto !== '' ? $proyecto : 'No especificado');

$categoriasMap = array(
    'filtraciones'             => 'Filtraciones',
    'muebles-puertas-ventanas' => 'Problemas en muebles, puertas o ventanas',
    'bano'                     => 'Artefactos o accesorios de baño',
    'cocina'                   => 'Equipos de cocina',
    'terminaciones'            => 'Problema de terminaciones',
    'electricas'               => 'Instalaciones eléctricas'
);
$categoriaNombre = isset($categoriasMap[$categoria]) ? $categoriasMap[$categoria] : ($categoria !== '' ? $categoria : 'No especificada');

$fecha = date('d/m/Y H:i');

// Escapar valores para HTML seguro
function h($str)
{
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

function filaTabla($etiqueta, $valorHtml, $esUltima)
{
    $borde = $esUltima ? 'none' : '1px solid #E8ECEF';
    return '<tr>'
         . '<td style="padding:12px 16px; background-color:#F8FAFB; color:#5C6873; font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; width:38%; border-bottom:' . $borde . '; border-right:1px solid #E8ECEF;">' . h($etiqueta) . '</td>'
         . '<td style="padding:12px 16px; background-color:#FFFFFF; color:#1D2630; font-size:14px; font-weight:500; border-bottom:' . $borde . ';">' . $valorHtml . '</td>'
         . '</tr>';
}

$emailLink = '<a href="mailto:' . h($email) . '" style="color:#050B14; text-decoration:underline; font-weight:600;">' . h($email) . '</a>';
$telLink   = '<a href="tel:' . h($telefono) . '" style="color:#1D2630; text-decoration:none;">' . h($telefono) . '</a>';

// Configuración según el tipo de formulario
if ($tipo === 'postventa') {
    $asunto         = "[Postventa Iandes] $proyectoNombre - Depto $depto - $nombre";
    $etiquetaHeader = "POSTVENTA";
    $tituloCorreo   = "Nueva Solicitud de Postventa";
    $subtitulo      = "Se ha ingresado un nuevo requerimiento técnico desde el portal de Postventa de Inmobiliaria Iandes.";
    $tituloMensaje  = "Descripción del Problema";

    $filasHtml  = filaTabla('Propietario', h($nombre), false)
                . filaTabla('RUT', h($rut !== '' ? $rut : 'No indicado'), false)
                . filaTabla('Proyecto', '<strong>' . h($proyectoNombre) . '</strong>', false)
                . filaTabla('Depto / Oficina', h($depto !== '' ? $depto : 'No indicado'), false)
                . filaTabla('Categoría', h($categoriaNombre), false)
                . filaTabla('Correo Electrónico', $emailLink, false)
                . filaTabla('Teléfono', $telLink, false)
                . filaTabla('Fecha de Ingreso', h($fecha), true);
} elseif ($tipo === 'futuros_proyectos') {
    $asunto         = "[Futuros Proyectos Iandes] $nombre";
    $etiquetaHeader = "FUTUROS PROYECTOS";
    $tituloCorreo   = "Inscripción a Futuros Proyectos";
    $subtitulo      = "Un interesado se ha registrado en la lista prioritaria para recibir información sobre nuevos proyectos de Inmobiliaria Iandes.";
    $tituloMensaje  = "Observaciones";

    $filasHtml  = filaTabla('Nombre Completo', h($nombre), false)
                . filaTabla('RUT', h($rut !== '' ? $rut : 'No indicado'), false)
                . filaTabla('Correo Electrónico', $emailLink, false)
                . filaTabla('Teléfono', $telLink, false)
                . filaTabla('Renta Líquida Mensual', '<strong>' . h($renta !== '' ? $renta : 'No indicada') . '</strong>', false)
                . filaTabla('Fecha de Inscripción', h($fecha), true);
} elseif ($tipo === 'inversionista') {
    $asunto         = "[Inversionista Iandes] $nombre";
    $etiquetaHeader = "INVERSIONISTAS";
    $tituloCorreo   = "Solicitud de Asesoría para Inversionistas";
    $subtitulo      = "Un inversionista ha solicitado contacto comercial desde la sección Inversionistas de Inmobiliaria Iandes.";
    $tituloMensaje  = "Comentarios / Requerimiento";

    $filasHtml  = filaTabla('Nombre Completo', h($nombre), false)
                . filaTabla('Monto a Invertir', '<strong>' . h($montoInversion !== '' ? $montoInversion : 'Por definir') . '</strong>', false)
                . filaTabla('Correo Electrónico', $emailLink, false)
                . filaTabla('Teléfono', $telLink, false)
                . filaTabla('Fecha de Solicitud', h($fecha), true);
} else {
    $asunto         = "[Contacto Web Iandes] $proyectoNombre - $nombre";
    $etiquetaHeader = "CONTACTO COMERCIAL";
    $tituloCorreo   = "Nueva Consulta Comercial";
    $subtitulo      = "Se ha recibido una nueva consulta de cliente desde el formulario de contacto de Inmobiliaria Iandes.";
    $tituloMensaje  = "Consulta o Mensaje del Cliente";

    $filasHtml  = filaTabla('Nombre Completo', h($nombre), false)
                . filaTabla('Proyecto / Tema', '<strong>' . h($proyectoNombre) . '</strong>', false)
                . filaTabla('Correo Electrónico', $emailLink, false)
                . filaTabla('Teléfono', $telLink, false)
                . filaTabla('Fecha de Solicitud', h($fecha), true);
}

$mensajeFormateado = ($mensaje !== '') ? nl2br(h($mensaje)) : '<span style="color:#8F9E9E; font-style:italic;">Sin mensaje adicional especificado por el cliente.</span>';

// Plantilla HTML Corporativa Iandes (Logo geométrico en HTML puro + botón Responder limpio)
$cuerpoHtml = '<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>' . h($tituloCorreo) . '</title>
</head>
<body style="margin:0; padding:0; background-color:#F4F6F6; font-family:Helvetica, Arial, sans-serif; -webkit-font-smoothing:antialiased;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#F4F6F6; padding:32px 16px;">
  <tr>
    <td align="center">
      <!-- Contenedor Principal -->
      <table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="max-width:600px; width:100%; background-color:#FFFFFF; border:1px solid #DCE2E6; border-radius:6px; overflow:hidden; box-shadow:0 6px 20px rgba(5,11,20,0.05);">
        
        <!-- Cabecera Oscura Corporativa Iandes -->
        <tr>
          <td style="background-color:#050B14; padding:22px 32px; border-bottom:4px solid #FFD100;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
              <tr>
                <td align="left" valign="middle">
                  <!-- Logotipo Corporativo Iandes (Vector HTML puro: nunca se rompe) -->
                  <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                    <tr>
                      <td valign="middle" style="padding-right:3px;">
                        <div style="width:11px; height:24px; background-color:#FFD100; font-size:1px; line-height:1px;">&nbsp;</div>
                      </td>
                      <td valign="middle" style="padding-right:10px;">
                        <div style="width:0; height:0; border-left:11px solid transparent; border-right:11px solid transparent; border-bottom:24px solid #8F9E9E; font-size:0; line-height:0;"></div>
                      </td>
                      <td valign="middle">
                        <span style="color:#FFFFFF; font-size:24px; font-weight:700; font-family:Helvetica, Arial, sans-serif; letter-spacing:0.5px; vertical-align:middle;">iAndes</span>
                        <span style="color:#8F9E9E; font-size:11px; text-transform:uppercase; letter-spacing:2px; margin-left:8px; font-family:Helvetica, Arial, sans-serif; vertical-align:middle; font-weight:500;">Inmobiliaria</span>
                      </td>
                    </tr>
                  </table>
                </td>
                <td align="right" valign="middle">
                  <span style="background-color:#FFD100; color:#050B14; font-size:11px; font-weight:800; padding:6px 12px; border-radius:3px; letter-spacing:0.8px; text-transform:uppercase; font-family:Helvetica, Arial, sans-serif; display:inline-block;">' . h($etiquetaHeader) . '</span>
                </td>
              </tr>
            </table>
          </td>
        </tr>

        <!-- Contenido Principal -->
        <tr>
          <td style="padding:32px;">
            <h1 style="margin:0 0 8px 0; color:#050B14; font-size:20px; font-weight:700;">' . h($tituloCorreo) . '</h1>
            <p style="margin:0 0 24px 0; color:#5C6873; font-size:14px; line-height:1.5;">' . h($subtitulo) . '</p>

            <!-- Cuadro de Datos del Cliente -->
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #E8ECEF; border-radius:4px; overflow:hidden; margin-bottom:24px;">
              ' . $filasHtml . '
            </table>

            <!-- Cuadro de Mensaje -->
            <div style="margin-bottom:28px;">
              <div style="font-size:11px; font-weight:700; color:#5C6873; text-transform:uppercase; letter-spacing:0.8px; margin-bottom:8px;">' . h($tituloMensaje) . '</div>
              <div style="background-color:#F8FAFB; border:1px solid #E8ECEF; border-left:4px solid #FFD100; padding:16px 18px; border-radius:4px; color:#1D2630; font-size:14px; line-height:1.6;">
                ' . $mensajeFormateado . '
              </div>
            </div>

            <!-- Botón de Acción Directa en Amarillo Corporativo -->
            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
              <tr>
                <td style="background-color:#FFD100; border-radius:4px; box-shadow:0 2px 6px rgba(0,0,0,0.08);">
                  <a href="mailto:' . h($email) . '?subject=' . rawurlencode('Re: ' . $asunto) . '" style="display:inline-block; padding:13px 32px; background-color:#FFD100; color:#050B14; font-family:Helvetica, Arial, sans-serif; font-size:13px; font-weight:800; text-decoration:none; text-transform:uppercase; letter-spacing:1px; border-radius:4px; border:1px solid #E5BC00;">
                    Responder
                  </a>
                </td>
              </tr>
            </table>
          </td>
        </tr>

        <!-- Pie del Correo -->
        <tr>
          <td style="background-color:#F8FAFB; padding:16px 32px; border-top:1px solid #E8ECEF; color:#8F9E9E; font-size:12px; line-height:1.5;">
            Este mensaje fue generado desde el formulario oficial de <strong>iandes.cl</strong>.<br>
            Puedes responder directamente a este correo para escribir a <a href="mailto:' . h($email) . '" style="color:#5C6873; text-decoration:underline;">' . h($email) . '</a>.
          </td>
        </tr>

      </table>
    </td>
  </tr>
</table>
</body>
</html>';

$asuntoCodificado  = "=?UTF-8?B?" . base64_encode($asunto) . "?=";
$remitenteNombre   = "=?UTF-8?B?" . base64_encode('Inmobiliaria Iandes') . "?=";
$responderNombre   = "=?UTF-8?B?" . base64_encode($nombre) . "?=";

$enviado     = false;
$metodoUsado = '';

// 1. PRIORIDAD 1: Envío SMTP autenticado (evita que HostGator descarte correos de @iandes.cl hacia @iandes.cl)
if (function_exists('stream_socket_client')) {
    $ctx = stream_context_create(array(
        'ssl' => array(
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'allow_self_signed' => true
        )
    ));

    $endpoints = array(
        'ssl://localhost:465',
        'ssl://mail.iandes.cl:465',
        'tcp://localhost:587',
        'tcp://localhost:25'
    );

    foreach ($endpoints as $ep) {
        $errno  = 0;
        $errstr = '';
        $fp     = @stream_socket_client($ep, $errno, $errstr, 4, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) {
            continue;
        }

        stream_set_timeout($fp, 5);
        $leer = function () use ($fp) {
            $res = '';
            while ($l = @fgets($fp, 515)) {
                $res .= $l;
                if (isset($l[3]) && $l[3] === ' ') {
                    break;
                }
            }
            return $res;
        };

        $saludo = $leer();
        if (strpos($saludo, '220') === 0) {
            @fwrite($fp, "EHLO iandes.cl\r\n");
            $ehlo = $leer();

            if (strpos($ep, ':587') !== false && strpos($ehlo, 'STARTTLS') !== false && function_exists('stream_socket_enable_crypto')) {
                @fwrite($fp, "STARTTLS\r\n");
                $tls = $leer();
                if (strpos($tls, '220') === 0) {
                    @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
                    @fwrite($fp, "EHLO iandes.cl\r\n");
                    $leer();
                }
            }

            @fwrite($fp, "AUTH LOGIN\r\n");
            $leer();
            @fwrite($fp, base64_encode($REMITENTE) . "\r\n");
            $leer();
            @fwrite($fp, base64_encode($SMTP_PASS) . "\r\n");
            $auth = $leer();

            if (strpos($auth, '235') === 0) {
                @fwrite($fp, "MAIL FROM:<$REMITENTE>\r\n");
                $leer();
                @fwrite($fp, "RCPT TO:<$DESTINO>\r\n");
                $rcpt = $leer();

                if (strpos($rcpt, '250') === 0 || strpos($rcpt, '251') === 0) {
                    @fwrite($fp, "DATA\r\n");
                    $dataRes = $leer();

                    if (strpos($dataRes, '354') === 0) {
                        $msgId = '<' . md5(uniqid((string)mt_rand(), true)) . '@iandes.cl>';
                        $mime  = "Date: " . date('r') . "\r\n"
                               . "To: <$DESTINO>\r\n"
                               . "From: $remitenteNombre <$REMITENTE>\r\n"
                               . "Reply-To: $responderNombre <$email>\r\n"
                               . "Subject: $asuntoCodificado\r\n"
                               . "Message-ID: $msgId\r\n"
                               . "MIME-Version: 1.0\r\n"
                               . "Content-Language: es-CL\r\n"
                               . "Content-Type: text/html; charset=UTF-8\r\n"
                               . "Content-Transfer-Encoding: 8bit\r\n\r\n"
                               . str_replace("\r\n.", "\r\n..", $cuerpoHtml) . "\r\n.\r\n";

                        @fwrite($fp, $mime);
                        $fin = $leer();
                        @fwrite($fp, "QUIT\r\n");
                        @fclose($fp);

                        if (strpos($fin, '250') === 0) {
                            $enviado     = true;
                            $metodoUsado = 'smtp:' . $ep;
                            break;
                        }
                    }
                }
            }
        }
        @fwrite($fp, "QUIT\r\n");
        @fclose($fp);
    }
}

// 2. RESPALDO: Función mail() nativa de HostGator si el socket SMTP no conectó
if (!$enviado && function_exists('mail')) {
    $cabeceras = "From: $remitenteNombre <" . $REMITENTE . ">\r\n"
               . "Reply-To: $responderNombre <" . $email . ">\r\n"
               . "Return-Path: " . $REMITENTE . "\r\n"
               . "Message-ID: <" . md5(uniqid((string)mt_rand(), true)) . "@iandes.cl>\r\n"
               . "MIME-Version: 1.0\r\n"
               . "Content-Language: es-CL\r\n"
               . "Content-Type: text/html; charset=UTF-8\r\n"
               . "Content-Transfer-Encoding: 8bit\r\n"
               . "X-Mailer: PHP/" . phpversion();

    $enviado = @mail($DESTINO, $asuntoCodificado, $cuerpoHtml, $cabeceras, "-f" . $REMITENTE);
    if (!$enviado) {
        $enviado = @mail($DESTINO, $asuntoCodificado, $cuerpoHtml, $cabeceras);
    }
    if ($enviado) {
        $metodoUsado = 'mail_nativo';
    }
}

if ($enviado) {
    salidaJson(true, '', $metodoUsado);
} else {
    salidaJson(false, 'No se pudo enviar el correo desde el servidor.');
}
