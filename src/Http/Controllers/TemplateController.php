<?php

namespace ESolution\WhatsApp\Http\Controllers;

use Dedoc\Scramble\Attributes\{BodyParameter, QueryParameter};
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use ESolution\WhatsApp\Models\{WhatsappAccount, WhatsappTemplate};
use ESolution\WhatsApp\Services\WhatsAppService;

class TemplateController extends Controller
{
    /** List message templates the user can access (paginated). */
    #[QueryParameter('whatsapp_account_id', 'Only templates of this account.', type: 'int')]
    public function index(Request $r)
    {
        return WhatsappTemplate::accessibleBy($r->user())
            ->when($r->whatsapp_account_id, fn($q,$id)=>$q->where('whatsapp_account_id',$id))
            ->paginate($r->get('per_page', 25));
    }

    /**
     * Create a message template.
     *
     * Stored locally with status `PENDING`; with `sync_to_meta` it is also submitted to Meta.
     */
    public function store(Request $r, WhatsAppService $svc)
    {
        $data = $r->validate([
            'whatsapp_account_id' => 'nullable|integer',
            'name' => 'required|string',
            'language' => 'required|string',
            'category' => 'nullable|string',
            'components' => 'required|array',
            'sync_to_meta' => 'boolean'
        ]);

        $acc = WhatsappAccount::resolveFor($r->user(), $data['whatsapp_account_id'] ?? null);
        $tpl = WhatsappTemplate::create([
            'whatsapp_account_id' => $acc->id ?: ($data['whatsapp_account_id'] ?? null),
            'name' => $data['name'],
            'language' => $data['language'],
            'category' => $data['category'] ?? null,
            'status' => 'PENDING',
            'components' => $data['components'],
        ]);

        if (!empty($data['sync_to_meta'])) {
            $svc->createTemplate($acc, [
                'name' => $tpl->name,
                'category' => $tpl->category ?? 'MARKETING',
                'language' => $tpl->language,
                'components' => $tpl->components,
            ]);
        }

        return response()->json($tpl, 201);
    }

    /** Show a message template. */
    public function show($id, Request $r) { return WhatsappTemplate::accessibleBy($r->user())->findOrFail($id); }

    /** Update a message template (local record only; only the sent fields change). */
    #[BodyParameter('name', type: 'string')]
    #[BodyParameter('language', type: 'string')]
    #[BodyParameter('category', type: 'string')]
    #[BodyParameter('components', type: 'array')]
    #[BodyParameter('status', type: 'string')]
    public function update($id, Request $r)
    {
        $tpl = WhatsappTemplate::accessibleBy($r->user())->findOrFail($id);
        $tpl->update($r->only(['name','language','category','components','status']));
        return $tpl;
    }

    /** Delete a message template. */
    public function destroy($id, Request $r) {
        $tpl = WhatsappTemplate::accessibleBy($r->user())->findOrFail($id);
        $tpl->delete();
        return response()->json(['deleted'=>true]);
    }

    /** Sync a template from Meta (placeholder: returns a message, changes nothing). */
    public function syncFromMeta($id, WhatsAppService $svc, Request $r)
    {
        $tpl = WhatsappTemplate::accessibleBy($r->user())->findOrFail($id);
        $acc = WhatsappAccount::resolveFor($r->user(), $tpl->whatsapp_account_id);
        return response()->json(['message'=>'Sync placeholder - filter from $svc->listTemplates()']);
    }
}
