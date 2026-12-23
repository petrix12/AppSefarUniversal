<?php

namespace App\Http\Controllers;

use App\Models\{AnalyticsDashboard, AnalyticsReport, AnalyticsWidget};
use App\Services\{AnalyticsCatalog, AnalyticsQuery};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AnalyticsController extends Controller
{
    public function __construct()
    {
        // A permission with the same name as a Gate must not bypass the internal
        // administrator boundary through Spatie's Gate::before callback.
        $this->middleware(function (Request $request, $next) {
            abort_unless($request->user() && AnalyticsCatalog::allowed($request->user()), 403);
            return $next($request);
        });
    }

    public function listing(Request $request, AnalyticsCatalog $catalog)
    {
        $this->ready();
        $analyticsBootstrap = [
            'modules' => $catalog->modules(),
            'reports' => AnalyticsReport::where('created_by_user_id', $request->user()->id)->latest('updated_at')->get(['id', 'name', 'definition']),
            'dashboards' => AnalyticsDashboard::where('created_by_user_id', $request->user()->id)->orderBy('name')->get(['id', 'name']),
            'urls' => ['catalog' => route('analytics.catalog', ['module' => '__module__']), 'preview' => route('analytics.preview'),
                'export' => route('analytics.export'), 'reports' => route('analytics.reports.store'), 'dashboards' => route('analytics.dashboards.store')],
            'csrf' => csrf_token(),
        ];
        // A literal placeholder is safe for clients replacing the module segment.
        $analyticsBootstrap['urls']['catalog'] = str_replace('__module__', '{module}', $analyticsBootstrap['urls']['catalog']);
        return response()->view('analytics.index', compact('analyticsBootstrap'))->header('Cache-Control', 'private, no-store');
    }

    public function catalog(string $module, AnalyticsCatalog $catalog)
    {
        return response()->json($catalog->publicModule($module))->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, AnalyticsQuery $query)
    {
        return response()->json($query->result($query->validate($request->all())))->header('Cache-Control', 'private, no-store');
    }

    public function export(Request $request, AnalyticsQuery $query)
    {
        $definition = $query->validate($request->all());
        $sql = $query->query($definition);
        if (\Illuminate\Support\Facades\DB::query()->fromSub((clone $sql)->reorder(), 'export_rows')->count() > 100000) {
            throw ValidationException::withMessages(['filters' => 'El reporte supera 100.000 filas. Añade filtros para exportarlo.']);
        }
        return response()->streamDownload(function () use ($sql, $query, $definition) {
            $stream = fopen('php://output', 'w'); fwrite($stream, "\xEF\xBB\xBF");
            $headers = $query->headers($definition);
            fputcsv($stream, array_column($headers, 'label'), ',', '"', '');
            foreach ($sql->cursor() as $row) {
                $values = $query->row($row, $definition);
                fputcsv($stream, array_map(fn ($header) => AnalyticsQuery::csvCell($values[$header['key']] ?? ''), $headers), ',', '"', '');
            }
            fclose($stream);
        }, 'reporte-'.now()->format('Y-m-d-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    public function saveReport(Request $request, AnalyticsQuery $query, ?AnalyticsReport $report = null)
    {
        $this->ready();
        if ($report) $this->owns($request, $report);
        $data = $request->validate(['name' => ['required', 'string', 'max:140'], 'definition' => ['required', 'array']]);
        $definition = $query->validate($data['definition']);
        $report ??= new AnalyticsReport;
        $report->created_by_user_id = $request->user()->id;
        $report->fill(['name' => $data['name'], 'definition' => $definition])->save();
        return response()->json($report)->header('Cache-Control', 'private, no-store');
    }

    public function deleteReport(Request $request, AnalyticsReport $report)
    {
        $this->owns($request, $report); $report->delete();
        return response()->json(['ok' => true]);
    }

    public function dashboard(Request $request, AnalyticsDashboard $dashboard, AnalyticsQuery $query)
    {
        $this->owns($request, $dashboard);
        $widgets = [];
        foreach ($dashboard->widgets()->with('report')->get() as $widget) {
            if (! $widget->report || (int) $widget->report->created_by_user_id !== (int) $request->user()->id) continue;
            $item = ['id' => $widget->id, 'report' => $widget->report];
            try { $item['result'] = $query->result($query->validate($widget->report->definition)); }
            catch (ValidationException) { $item['error'] = 'Revisa los campos y filtros del reporte guardado.'; }
            $widgets[] = $item;
        }
        return response()->json(['id' => $dashboard->id, 'name' => $dashboard->name, 'widgets' => $widgets])->header('Cache-Control', 'private, no-store');
    }

    public function saveDashboard(Request $request)
    {
        $this->ready();
        $data = $request->validate(['name' => ['required', 'string', 'max:140']]);
        $dashboard = new AnalyticsDashboard($data); $dashboard->created_by_user_id = $request->user()->id; $dashboard->save();
        return response()->json($dashboard);
    }

    public function deleteDashboard(Request $request, AnalyticsDashboard $dashboard)
    {
        $this->owns($request, $dashboard); $dashboard->delete();
        return response()->json(['ok' => true]);
    }

    public function addWidget(Request $request, AnalyticsDashboard $dashboard)
    {
        $this->owns($request, $dashboard);
        $data = $request->validate(['report_id' => ['required', 'integer']]);
        $report = AnalyticsReport::where('created_by_user_id', $request->user()->id)->findOrFail($data['report_id']);
        abort_if($dashboard->widgets()->count() >= 12, 422, 'Cada dashboard admite hasta 12 reportes.');
        $widget = $dashboard->widgets()->firstOrCreate(['analytics_report_id' => $report->id], ['sort_order' => $dashboard->widgets()->count()]);
        return response()->json($widget);
    }

    public function deleteWidget(Request $request, AnalyticsDashboard $dashboard, AnalyticsWidget $widget)
    {
        $this->owns($request, $dashboard); abort_unless((int) $widget->analytics_dashboard_id === (int) $dashboard->id, 404);
        $widget->delete(); return response()->json(['ok' => true]);
    }

    private function owns(Request $request, $record): void
    {
        abort_unless((int) $record->created_by_user_id === (int) $request->user()->id, 404);
    }

    private function ready(): void
    {
        abort_unless(Schema::hasTable('analytics_reports') && Schema::hasTable('analytics_dashboards') && Schema::hasTable('analytics_widgets'), 503,
            'Instala la actualización de reportes antes de continuar.');
    }
}
