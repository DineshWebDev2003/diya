<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use Illuminate\Http\Request;

class SupportTicketController extends Controller
{
    // User's own tickets
    public function index(Request $request)
    {
        $tickets = SupportTicket::where('user_id', $request->user()->id)
            ->orderBy('created_at', 'desc')
            ->get();
        return response()->json($tickets);
    }

    public function show(Request $request, $id)
    {
        $ticket = SupportTicket::where('user_id', $request->user()->id)->findOrFail($id);
        return response()->json($ticket);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'category' => 'nullable|string|max:100',
            'priority' => 'nullable|string|in:Low,Medium,High,Urgent',
            'profile_id' => 'nullable|string|max:60',
            'subject' => 'required|string|max:255',
            'message' => 'required|string',
            'screenshot' => 'nullable|image|max:5120',
        ]);

        $category = $data['category'] ?? 'General';
        $priority = $data['priority'] ?? 'Medium';
        $profileId = $data['profile_id'] ?: ($request->user()->profile?->display_id ?? ('#' . $request->user()->id));

        $fullMessage = "[Priority: {$priority}] [Profile ID: {$profileId}]\n" . $data['message'];

        if ($request->hasFile('screenshot')) {
            $path = $request->file('screenshot')->store('tickets', 'public');
            $url = asset('storage/' . $path);
            $fullMessage .= "\n\nScreenshot: {$url}";
        }

        $ticket = SupportTicket::create([
            'user_id' => $request->user()->id,
            'category' => $category,
            'subject' => $data['subject'],
            'message' => $fullMessage,
            'status' => 'open',
        ]);

        return response()->json(['message' => 'Ticket created successfully', 'ticket' => $ticket], 201);
    }

    // Admin/Staff - list all tickets
    public function adminIndex(Request $request)
    {
        $tickets = SupportTicket::with('user.memberProfile')->orderBy('created_at', 'desc')->get();
        return response()->json($tickets);
    }

    // Admin/Staff - view single ticket
    public function adminShow($id)
    {
        $ticket = SupportTicket::with('user.memberProfile')->findOrFail($id);
        return response()->json($ticket);
    }

    // Admin/Staff - reply and/or update status
    public function adminReply(Request $request, $id)
    {
        $data = $request->validate([
            'admin_reply' => 'required|string',
            'status' => 'nullable|string|in:open,closed,in_progress',
        ]);

        $ticket = SupportTicket::findOrFail($id);
        $ticket->admin_reply = $data['admin_reply'];
        $ticket->replied_at = now();
        if (!empty($data['status'])) {
            $ticket->status = $data['status'];
        }
        $ticket->save();

        return response()->json(['message' => 'Reply sent successfully', 'ticket' => $ticket]);
    }
}
