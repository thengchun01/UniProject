<?php
/** Shared, table-based authentication email for Gmail, Outlook and mobile. */
function psm_auth_email_html(string $title, string $name, string $intro, string $action, string $link, string $expiry, string $notice, string $code = ''): string
{
    $esc = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $greeting = $name !== '' ? 'Hi ' . $name . ',' : 'Hello,';
    $codeHtml = $code === '' ? '' : '<tr><td style="padding:0 30px 24px"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f5f2fa;border:1px solid #e3dced;border-radius:12px"><tr><td align="center" style="padding:19px 12px;font-family:Arial,sans-serif;color:#342153"><div style="font-size:11px;letter-spacing:2px;font-weight:bold">ACTIVATION CODE</div><div style="font-size:32px;font-weight:bold;letter-spacing:7px;padding-top:8px">' . $esc($code) . '</div></td></tr></table></td></tr>';
    $button = $link === '' ? '' : '<tr><td align="center" style="padding:0 30px 22px"><table role="presentation" cellspacing="0" cellpadding="0"><tr><td bgcolor="#39245b" style="border-radius:8px"><a href="' . $esc($link) . '" style="display:inline-block;padding:15px 28px;color:#ffffff;font-family:Arial,sans-serif;font-size:15px;font-weight:bold;text-decoration:none">' . $esc($action) . '</a></td></tr></table></td></tr>';
    $fallback = $link === '' ? '' : '<p style="font-size:12px;color:#655d71;line-height:1.6;margin:14px 0 0">If the button does not work, copy this link:<br><a style="color:#39245b;word-break:break-all" href="' . $esc($link) . '">' . $esc($link) . '</a></p>';
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $esc($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#f3f1f7"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#f3f1f7"><tr><td align="center" style="padding:30px 12px">'
        . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#ffffff" style="max-width:560px;border:1px solid #e1dbe8;border-radius:16px;font-family:Arial,Helvetica,sans-serif;color:#211a2b">'
        . '<tr><td align="center" bgcolor="#39245b" style="padding:26px 24px;border-radius:15px 15px 0 0;color:#ffffff"><span style="font-size:29px;font-weight:bold;letter-spacing:1px">Tasto</span><br><span style="font-size:11px;letter-spacing:2px;color:#e1d5f5">SMART PIANO LEARNING</span></td></tr>'
        . '<tr><td style="padding:30px 30px 22px"><h1 style="margin:0 0 16px;font-size:25px;line-height:1.3;color:#211a2b">' . $esc($title) . '</h1><p style="margin:0 0 10px;font-size:15px;line-height:1.6">' . $esc($greeting) . '</p><p style="margin:0;font-size:15px;line-height:1.6;color:#51495d">' . $esc($intro) . '</p></td></tr>'
        . $codeHtml . $button
        . '<tr><td style="padding:0 30px 26px;font-size:13px;line-height:1.6;color:#51495d"><p style="margin:0">' . $esc($expiry) . '</p>' . $fallback . '</td></tr>'
        . '<tr><td bgcolor="#f8f6fb" style="border-top:1px solid #e1dbe8;border-radius:0 0 15px 15px;padding:20px 30px;font-size:12px;line-height:1.6;color:#655d71">' . $esc($notice) . '<p style="margin:12px 0 0;font-weight:bold;color:#39245b">Tasto &middot; Account security</p></td></tr>'
        . '</table></td></tr></table></body></html>';
}
