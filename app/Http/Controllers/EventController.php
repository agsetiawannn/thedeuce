<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use App\Models\Event;

class EventController extends Controller
{
    public function index(Request $request)
    {
        $tab = $request->query('tab', 'upcoming');
        $query = Event::query();

        if ($tab === 'past') {
            $query->whereDate('event_date', '<', \Carbon\Carbon::now('Asia/Makassar')->toDateString())
                  ->where('status', 'ended')
                  ->orderBy('event_date', 'desc');
        } else {
            $query->where(function($q) {
                $q->whereDate('event_date', '>=', \Carbon\Carbon::now('Asia/Makassar')->toDateString())
                  ->orWhere('status', '!=', 'ended');
            })
            ->orderBy('event_date', 'asc');
        }

        $events = $query->get();

        return Inertia::render('Event/Index', [
            'events' => $events,
            'tab' => $tab,
        ]);
    }

    private function isAdmin($user)
    {
        if (!$user || !$user->email) return false;
        $allowed = [
            'anandazhou09@gmail.com', 
            'idabagusadhya@gmail.com', 
            'abiseka33@gmail.com', 
            'setiawan18221@gmail.com',
            'adiinugrahaa99@gmail.com'
        ];
        return in_array(strtolower($user->email), $allowed);
    }

    public function store(Request $request)
    {
        if (!$this->isAdmin($request->user())) {
            return redirect()->route('events.index')->with('error', 'Unauthorized action.');
        }

        $validated = $request->validate([
            'event_name' => 'required|string|max:100',
            'event_date' => 'required|date',
            'event_time' => 'required|string|max:100',
            'location' => 'required|string|max:150',
            'kuyy_link' => 'nullable|url|max:255',
            'event_format' => 'nullable|string|in:regular,fixed_partner',
        ]);

        // Generate a new event_id (e.g. E0010)
        $lastEvent = Event::orderBy('event_id', 'desc')->first();
        $nextId = 'E0001';
        if ($lastEvent && preg_match('/^E(\d+)$/', $lastEvent->event_id, $matches)) {
            $nextId = 'E' . str_pad((int)$matches[1] + 1, 4, '0', STR_PAD_LEFT);
        }

        Event::create([
            'event_id' => $nextId,
            'event_name' => $validated['event_name'],
            'event_date' => $validated['event_date'],
            'event_time' => $validated['event_time'],
            'location' => $validated['location'],
            'kuyy_link' => $validated['kuyy_link'] ?? null,
            'event_format' => $validated['event_format'] ?? 'regular',
        ]);

        return redirect()->route('events.index');
    }

    public function show(Request $request, $id)
    {
        $event = Event::with(['results.member.user', 'photos'])->findOrFail($id);
        $allMembers = $this->isAdmin($request->user())
            ? \App\Models\Member::orderBy('name', 'asc')->get(['member_id', 'name', 'status_tier', 'lifetime_points'])
            : [];
        
        return Inertia::render('Event/Show', [
            'event' => $event,
            'participants' => $event->results,
            'allMembers' => $allMembers,
            'eventPhotos' => $event->photos->map(function ($photo) {
                return [
                    'id' => $photo->id,
                    'filename' => $photo->filename,
                    'url' => '/storage/' . $photo->path,
                ];
            }),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        if (!$this->isAdmin($request->user())) {
            return redirect()->route('events.show', $id)->with('error', 'Unauthorized action.');
        }

        $event = Event::findOrFail($id);
        
        // Deduct points for all results and delete them
        $results = \App\Models\Result::where('event_id', $id)->get();
        foreach ($results as $result) {
            $member = \App\Models\Member::where('member_id', $result->member_id)->first();
            if ($member) {
                $pointsToDeduct = $result->event_points ?? 10;
                $newPoints = max(0, $member->lifetime_points - $pointsToDeduct);
                
                $newTier = 'DIAMOND';
                if ($newPoints >= 4500) { $newTier = 'ACE'; }
                elseif ($newPoints >= 2000) { $newTier = 'SPADE'; }
                elseif ($newPoints >= 1000) { $newTier = 'HEART'; }
                elseif ($newPoints >= 350) { $newTier = 'CLUB'; }

                $member->update([
                    'lifetime_points' => $newPoints,
                    'status_tier' => $newTier
                ]);
            }
            $result->delete();
            if ($member) {
                $member->updateStats();
            }
        }
        
        $event->delete();

        return redirect()->route('events.index')->with('success', 'Event deleted successfully.');
    }

    public function checkin(Request $request, $id)
    {
        $event = Event::findOrFail($id);
        
        // Find member from logged in user (or dummy check for testing)
        $user = $request->user();
        if (!$user) {
            return redirect()->route('events.show', $id)->with('error', 'You must be logged in.');
        }

        $member = \App\Models\Member::where('user_id', $user->id)->first();
        if (!$member) {
            return redirect()->route('events.show', $id)->with('error', 'You are not a member.');
        }

        // Ensure not already checked in
        $alreadyCheckedIn = \App\Models\Result::where('event_id', $id)
            ->where('member_id', $member->member_id)
            ->exists();

        if ($alreadyCheckedIn) {
            return redirect()->route('events.show', $id)->with('error', 'You have already checked in for this event.');
        }

        $team = $request->query('team');
        $teamName = null;
        if ($event->event_format === 'fixed_partner' && $team) {
            $teamName = 'Team ' . $team;
            $teamMembersCount = \App\Models\Result::where('event_id', $id)
                ->where('team_name', $teamName)
                ->count();
            if ($teamMembersCount >= 2) {
                return redirect()->route('events.show', $id)->with('error', $teamName . ' is already full.');
            }
        }

        \App\Models\Result::create([
                'event_id' => $id,
                'member_id' => $member->member_id,
                'name' => $member->name,
                'result_date' => $event->event_date,
                'event_points' => 10,
                'team_name' => $teamName,
            ]);
            
            // Add 10 CP to member's lifetime points using addPoints which handles tiers and notifications
            $member->addPoints(10, 'points_checkin', $id);

        return redirect()->route('events.show', $id)->with('success', 'Checked in successfully!');
    }

    public function addPlayer(Request $request, $id)
    {
        if (!$this->isAdmin($request->user())) {
            return redirect()->route('events.show', $id)->with('error', 'Unauthorized action.');
        }

        $event = Event::findOrFail($id);
        if ($event->status === 'ended') {
            return redirect()->back()->with('error', 'Cannot add player to an ended session.');
        }

        $validated = $request->validate([
            'member_id' => 'required|string|exists:members,member_id',
            'team' => 'nullable|integer|min:1|max:4',
        ]);

        $member = \App\Models\Member::where('member_id', $validated['member_id'])->firstOrFail();

        $alreadyCheckedIn = \App\Models\Result::where('event_id', $id)
            ->where('member_id', $member->member_id)
            ->exists();

        if ($alreadyCheckedIn) {
            return redirect()->back()->with('error', "{$member->name} is already checked in for this event.");
        }

        $teamName = null;
        if ($event->event_format === 'fixed_partner') {
            $teamNum = $validated['team'] ?? null;
            if (!$teamNum) {
                return redirect()->back()->with('error', 'Please select a team for fixed partner event.');
            }
            $teamName = 'Team ' . $teamNum;
            $teamMembersCount = \App\Models\Result::where('event_id', $id)
                ->where('team_name', $teamName)
                ->count();
            if ($teamMembersCount >= 2) {
                return redirect()->back()->with('error', "{$teamName} is already full.");
            }
        }

        \App\Models\Result::create([
            'event_id' => $id,
            'member_id' => $member->member_id,
            'name' => $member->name,
            'result_date' => $event->event_date,
            'event_points' => 10,
            'team_name' => $teamName,
        ]);

        $member->addPoints(10, 'points_checkin', $id);

        return redirect()->back()->with('success', "{$member->name} added successfully!");
    }

    public function deleteCheckin(Request $request, $id, $result_id)
    {
        if (!$this->isAdmin($request->user())) {
            return redirect()->route('events.show', $id)->with('error', 'Unauthorized action.');
        }

        $result = \App\Models\Result::where('event_id', $id)->where('result_id', $result_id)->first();
        if ($result) {
            $member = \App\Models\Member::where('member_id', $result->member_id)->first();
            if ($member) {
                $pointsToDeduct = $result->event_points ?? 10;
                $newPoints = max(0, $member->lifetime_points - $pointsToDeduct);
                
                $newTier = 'DIAMOND';
                if ($newPoints >= 4500) { $newTier = 'ACE'; }
                elseif ($newPoints >= 2000) { $newTier = 'SPADE'; }
                elseif ($newPoints >= 1000) { $newTier = 'HEART'; }
                elseif ($newPoints >= 350) { $newTier = 'CLUB'; }

                $member->update([
                    'lifetime_points' => $newPoints,
                    'status_tier' => $newTier
                ]);
            }
            $result->delete();
            if ($member) {
                $member->updateStats();
            }
        }

        return redirect()->back()->with('success', 'Participant removed.');
    }

    public function endSession(Request $request, $id)
    {
        if (!$this->isAdmin($request->user())) {
            return redirect()->route('events.show', $id)->with('error', 'Unauthorized action.');
        }

        $event = Event::findOrFail($id);
        
        if ($event->status === 'ended') {
            return redirect()->back()->with('error', 'Session already ended.');
        }

        // $request->placements = [{ result_id: 1, finish: 1 }, { result_id: 2, finish: 2 }]
        $placements = $request->input('placements', []);

        $cpMap = [
            1 => 25,
            2 => 18,
            3 => 12,
            4 => 8,
            5 => 6,
            6 => 4,
            7 => 2,
            8 => 1,
        ];
        
        if ($event->event_format === 'fixed_partner') {
            $cpMap = [
                1 => 25,
                2 => 12,
                3 => 6,
                4 => 2,
            ];
        }

        foreach ($placements as $place) {
            $result = \App\Models\Result::find($place['result_id']);
            if ($result) {
                $finish = !empty($place['finish']) ? (int)$place['finish'] : null;
                $cp = $finish ? ($cpMap[$finish] ?? 0) : 0;
                
                // Update result with additional placement points and wins/losses/diff
                $result->update([
                    'finish' => $finish,
                    'attendance' => count($placements),
                    'placement_bonus' => $cp,
                    'event_points' => 10 + $cp,
                    'wins' => isset($place['wins']) ? (int)$place['wins'] : 0,
                    'losses' => isset($place['losses']) ? (int)$place['losses'] : 0,
                    'diff' => isset($place['diff']) ? (int)$place['diff'] : 0,
                ]);

                if ($finish) {
                    $member = \App\Models\Member::where('member_id', $result->member_id)->first();
                    if ($member) {
                        if ($cp > 0) {
                            $member->addPoints($cp, 'points_placement', $id);
                        }
                        $member->updateStats();
                    }
                } else {
                    $member = \App\Models\Member::where('member_id', $result->member_id)->first();
                    if ($member) {
                        $member->updateStats();
                    }
                }
            }
        }

        $event->update(['status' => 'ended']);

        return redirect()->back();
    }

    public function updateResult(Request $request, $id)
    {
        if (!$this->isAdmin($request->user())) {
            return redirect()->route('events.show', $id)->with('error', 'Unauthorized action.');
        }

        $resultId = $request->input('result_id');
        $result = \App\Models\Result::findOrFail($resultId);
        
        $wins = $request->input('wins');
        $losses = $request->input('losses');
        $diff = $request->input('diff');
        $finish = $request->input('finish');
        
        $event = Event::findOrFail($id);
        
        // Handle CP differences if placement changed (Optional, simple implementation first)
        $cpMap = [1 => 25, 2 => 18, 3 => 12, 4 => 8, 5 => 6, 6 => 4, 7 => 2, 8 => 1];
        if ($event->event_format === 'fixed_partner') {
            $cpMap = [1 => 25, 2 => 12, 3 => 6, 4 => 2];
        }
        $newCp = $finish ? ($cpMap[$finish] ?? 0) : 0;
        $oldCp = $result->placement_bonus;
        $cpDiff = $newCp - $oldCp;

        $result->update([
            'wins' => isset($wins) ? (int)$wins : 0,
            'losses' => isset($losses) ? (int)$losses : 0,
            'diff' => isset($diff) ? (int)$diff : 0,
            'finish' => !empty($finish) ? (int)$finish : null,
            'placement_bonus' => $newCp,
            'event_points' => 10 + $newCp
        ]);

        $member = \App\Models\Member::where('member_id', $result->member_id)->first();
        if ($member) {
            if ($cpDiff !== 0) {
                $newPoints = max(0, $member->lifetime_points + $cpDiff);
                $newTier = 'DIAMOND';
                if ($newPoints >= 4500) { $newTier = 'ACE'; }
                elseif ($newPoints >= 2000) { $newTier = 'SPADE'; }
                elseif ($newPoints >= 1000) { $newTier = 'HEART'; }
                elseif ($newPoints >= 350) { $newTier = 'CLUB'; }

                $member->update([
                    'lifetime_points' => $newPoints,
                    'status_tier' => $newTier
                ]);
            }
            $member->updateStats();
        }

        return redirect()->back();
    }
}
