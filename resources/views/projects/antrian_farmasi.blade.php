<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <title>Antrian Obat | {{ config('app.name') }}</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@3.4.1/dist/css/bootstrap.min.css" crossorigin="anonymous">
    <link href="https://fonts.googleapis.com/css?family=Nunito:200,600" rel="stylesheet">
    <style type="text/css">
        html, body {
            background-color: #3AA6B9;
            color: #636b6f;
            font-family: 'Nunito', sans-serif;
            font-weight: 200;
            margin: 0;
        }
        * { box-sizing: border-box; text-align: center; }
        /* dr. Yoga 2026-12-02: sisi kanan terpotong di TV farmasi — lebar ikut layar + margin aman (overscan TV) */
        @media (min-width: 1px){
            .container { width: 100%; max-width: 100%; height: 100vh; padding: 0 3vw 0 2vw; overflow: hidden; }
        }
        [class*="col-"] { background-color: #3AA6B9; }
        table tr td, table tr th { background-color: #fff; }
        .bw { background-color: #ffffff !important; }

        .header { font-size: 22px; font-weight: 900; text-align: left; height: 50px; }
        .logo { width: 100%; background-color: #C1ECE4; border-radius: 14px; margin: 4px auto; padding: 0px 12px; max-height: 42px; }
        .waktu { color: #fff; text-align: right; font-weight: 1200; padding: 0 18px 0 0; }
        #jam { font-size: 32px; margin-left: 14px; }

        .container_antrian {
            background-color: #ffffff;
            border-radius: 17px;
            padding: 6px 4px;
            margin: 0px 0px 8px 0px;
        }
        .container_antrian_farmasi { height: 82vh; }

        .title_antrian_farmasi {
            border-radius: 200px;
            padding: 4px 24px;
            margin: 0px 14px;
            color: #ffffff;
            font-weight: 900;
            font-size: 18px;
            background-color: #3AA6B9;
        }

        .table-farmasi { font-size: 14px; margin-bottom: 0; }
        .table-farmasi > thead > tr > th,
        .table-farmasi > tbody > tr > td {
            border: none;
            padding: 3px 6px;
            vertical-align: middle;
        }
        .table-farmasi > thead > tr > th { font-size: 12px; padding: 4px 6px; }
        table tr td:nth-child(1) { text-align: center; font-weight: 900; }
        table tr th { text-align: center; }

        .badge {
            display: inline-block;
            padding: 3px 10px;
            border-radius: 20px;
            font-weight: 900;
            font-size: 11px;
            color: #fff;
            line-height: 1.2;
        }
        .badge-menunggu         { background-color: #C63D2F; }
        .badge-diproses         { background-color: #FFBB5C; color: #222; }
        .badge-tunggu_dipanggil { background-color: #3AA6B9; }
        .badge-siap_diambil     { background-color: #3B6345; }

        .empty-row td { text-align: center !important; color: #999; font-style: italic; font-weight: 200; }

        .row-no-padding [class*="col-"] { padding-left: 10px; padding-right: 0; }
        .mr-10 { margin-right: 15px !important; }

        .disclaimer {
            background-color: #ffffff;
            border-radius: 12px;
            margin: 0 10px;
            padding: 4px 16px;
            color: #3AA6B9;
            text-align: center;
        }
        .disclaimer .tagline {
            font-size: 14px;
            font-weight: 900;
            color: #3B6345;
            letter-spacing: 0.5px;
        }
    </style>
</head>
<body>
<div class="container">
    <div class="row header">
        <div class="col-xs-12 col-sm-2 col-md-2 col-lg-2">
            <img src="{{ secure_url('images/logo.png') }}" class="logo">
        </div>
        <div class="col-xs-12 col-sm-10 col-md-10 col-lg-10 waktu">
            <span id="hari">&nbsp;</span>
            <span id="jam">&nbsp;</span>
        </div>
    </div>

    <div class="row row-no-padding">
        <div class="col-xs-12 col-sm-6 col-md-6 col-lg-6">
            <div class="container_antrian container_antrian_farmasi">
                <div class="title_antrian_farmasi">Antrian Obat Jadi</div>
                <table class="table bw table-farmasi">
                    <thead>
                        <tr>
                            <th class="text-center">No</th>
                            <th class="text-center">Nama Pasien</th>
                            <th class="text-center">Status</th>
                        </tr>
                    </thead>
                    <tbody id="container_antrian_obat_jadi">
                        <tr class="empty-row"><td colspan="3">Memuat data...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="col-xs-12 col-sm-6 col-md-6 col-lg-6">
            <div class="container_antrian mr-10 container_antrian_farmasi">
                <div class="title_antrian_farmasi">Antrian Obat Racikan</div>
                <table class="table bw table-farmasi">
                    <thead>
                        <tr>
                            <th class="text-center">No</th>
                            <th class="text-center">Nama Pasien</th>
                            <th class="text-center">Status</th>
                        </tr>
                    </thead>
                    <tbody id="container_antrian_obat_racikan">
                        <tr class="empty-row"><td colspan="3">Memuat data...</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="row row-no-padding">
        <div class="col-xs-12">
            <div class="disclaimer">
                <div class="tagline">Kesabaran Anda, Ketelitian Kami</div>
            </div>
        </div>
    </div>
</div>

<script src="https://ajax.googleapis.com/ajax/libs/jquery/3.4.1/jquery.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/moment.js/2.24.0/moment.min.js"></script>
<script src="{!! secure_url('js/moment.locale.js') !!}"></script>
<script src="https://js.pusher.com/5.1/pusher.min.js"></script>
@include('partials.realtime_shim')
<script>
    moment.locale('id');
    window.setInterval(function () {
        $('#hari').html(moment().format('dddd, DD MMMM YYYY'));
        $('#jam').html(moment().format('HH:mm:ss'));
    }, 1000);

    var dataUrl  = "{{ url('project/antrian_farmasi/data') }}";
    var lastData = { jadi: [], racikan: [] };

    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function renderRows(rows) {
        if (!rows || rows.length === 0) {
            return '<tr class="empty-row"><td colspan="3">Tidak ada antrian obat saat ini</td></tr>';
        }
        var html = '';
        for (var i = 0; i < rows.length; i++) {
            var r = rows[i];
            html += '<tr>'
                 +   '<td>' + escapeHtml(r.nomor_antrian) + '</td>'
                 +   '<td>' + escapeHtml(r.nama_pasien) + '</td>'
                 +   '<td><span class="badge badge-' + escapeHtml(r.status_kode) + '">'
                 +     escapeHtml(r.status_label)
                 +   '</span></td>'
                 + '</tr>';
        }
        return html;
    }

    function renderAll() {
        $('#container_antrian_obat_jadi').html(renderRows(lastData.jadi));
        $('#container_antrian_obat_racikan').html(renderRows(lastData.racikan));
    }

    function refresh() {
        $.ajax({ url: dataUrl, cache: false, dataType: 'json' })
            .done(function (data) {
                lastData = { jadi: data.jadi || [], racikan: data.racikan || [] };
                renderAll();
            });
    }

    $(function () {
        refresh();
        setInterval(refresh, 20000);
        // dr. Yoga 2026-12-02: muat ulang halaman tiap 30 menit supaya perubahan tampilan otomatis terpakai di TV.
        setTimeout(function () { location.reload(); }, 30 * 60 * 1000);

        try {
            var pusher  = new Pusher("{{ env('PUSHER_APP_KEY') }}", {
                cluster: "{{ env('PUSHER_APP_CLUSTER') }}",
                forceTLS: true
            });
            var channel = pusher.subscribe('my-channel');
            channel.bind('farmasi-updated', function () { refresh(); });
            channel.bind('form-submitted',  function () { refresh(); });
        } catch (e) {
            console.warn('Pusher tidak aktif, fallback ke polling:', e);
        }
    });
</script>
</body>
</html>
