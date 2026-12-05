import http from "node:http";

const HOST = process.env.MOCK_LLM_HOST || "0.0.0.0";
const PORT = Number(process.env.MOCK_LLM_PORT || 20199);
const MODEL = process.env.MOCK_LLM_MODEL || "mock-chat-model";

function parseJsonSafe(raw) {
  try {
    return JSON.parse(raw);
  } catch {
    return null;
  }
}

function extractToolOutputsAfterLastUser(messages) {
  const callNames = new Map();
  let lastUserIdx = -1;
  for (let i = 0; i < messages.length; i += 1) {
    const m = messages[i];
    if (m?.role === "user") {
      lastUserIdx = i;
    } else if (m?.role === "assistant" && Array.isArray(m.tool_calls)) {
      for (const tc of m.tool_calls) {
        if (tc?.id && tc?.function?.name) {
          callNames.set(String(tc.id), String(tc.function.name));
        }
      }
    }
  }

  const lastUserText = lastUserIdx >= 0 ? String(messages[lastUserIdx]?.content || "") : "";
  const turnTools = [];
  for (let i = lastUserIdx + 1; i < messages.length; i += 1) {
    const m = messages[i];
    if (m?.role === "tool") {
      const envelope = parseJsonSafe(String(m.content || "")) || {};
      const data = envelope && typeof envelope === "object" && "ok" in envelope ? envelope.data : envelope;
      const toolName = String(m.name || callNames.get(String(m.tool_call_id || "")) || "");
      turnTools.push({ name: toolName, envelope, data });
    }
  }
  return { lastUserText, turnTools };
}

function buildCompletion(messagePayload) {
  return {
    id: `chatcmpl-mock-${Date.now()}`,
    object: "chat.completion",
    created: Math.floor(Date.now() / 1000),
    model: MODEL,
    choices: [
      {
        index: 0,
        message: messagePayload,
        finish_reason: messagePayload.tool_calls ? "tool_calls" : "stop",
      },
    ],
  };
}

function toolCallMessage(name, args) {
  return buildCompletion({
    role: "assistant",
    content: null,
    tool_calls: [
      {
        id: `call_${name}_${Math.random().toString(36).slice(2, 8)}`,
        type: "function",
        function: {
          name,
          arguments: JSON.stringify(args),
        },
      },
    ],
  });
}

function textMessage(obj) {
  return buildCompletion({
    role: "assistant",
    content: typeof obj === "string" ? obj : JSON.stringify(obj),
  });
}

function decideNextAction(body) {
  const messages = Array.isArray(body?.messages) ? body.messages : [];
  const { lastUserText, turnTools } = extractToolOutputsAfterLastUser(messages);
  const norm = lastUserText.toLowerCase();

  const searchedRooms = turnTools.find(
    (t) =>
      (t.name === "search_rooms" || t.name === "search_studios") &&
      (Array.isArray(t.data?.items) || Array.isArray(t.data?.relaxedItems))
  );
  const resolvedRooms = turnTools.find(
    (t) => t.name === "resolve_room" && Array.isArray(t.data?.items) && t.data.items.length > 0
  );
  const ratesResult = turnTools.find(
    (t) => t.name === "get_room_rates" && Array.isArray(t.data?.rates)
  );
  const draftResult = turnTools.find((t) => t.name === "create_booking_draft");
  const contactResult = turnTools.find((t) => t.name === "get_studio_contact");

  // 1. Booking draft / Chat-to-Checkout intent
  if (norm.includes("bản nháp") || norm.includes("đặt phòng") || norm.includes("draft")) {
    if (draftResult) {
      return textMessage({ kind: "booking_draft" });
    }
    if (ratesResult) {
      const roomId = Number(ratesResult.data.roomId);
      const rates = ratesResult.data.rates || [];
      const chosenRate = rates.find((r) => r.rateUnit === "hour") || rates[0];
      const rateId = Number(chosenRate?.rate_id || 0);
      if (roomId > 0 && rateId > 0) {
        const unitMinutes = Number(chosenRate?.unit_minutes || 60);
        const minUnits = Math.max(1, Number(chosenRate?.minimum_units || 1));
        const durationHours = unitMinutes >= 1440 ? 24 * minUnits : Math.max(2, Math.ceil((unitMinutes * minUnits) / 60));
        const startHour = 10;
        const endHour = Math.min(20, startHour + durationHours);
        const startStr = unitMinutes >= 1440 ? "2099-09-20 09:00:00" : `2099-09-20 ${String(startHour).padStart(2, "0")}:00:00`;
        const endStr =
          unitMinutes >= 1440
            ? "2099-09-21 09:00:00"
            : `2099-09-20 ${String(endHour).padStart(2, "0")}:00:00`;
        return toolCallMessage("create_booking_draft", {
          room_id: roomId,
          rate_id: rateId,
          start_time: startStr,
          end_time: endStr,
          party_size: 2,
        });
      }
    }
    if (searchedRooms) {
      const items = searchedRooms.data.items?.length ? searchedRooms.data.items : searchedRooms.data.relaxedItems || [];
      if (items.length > 0) {
        return toolCallMessage("get_room_rates", { roomId: Number(items[0].roomId) });
      }
    }
    if (resolvedRooms) {
      return toolCallMessage("get_room_rates", { roomId: Number(resolvedRooms.data.items[0].roomId) });
    }
    const roomIdMatch = lastUserText.match(/phòng\s*#?(\d+)/i);
    if (roomIdMatch) {
      return toolCallMessage("get_room_rates", { roomId: Number(roomIdMatch[1]) });
    }
    return toolCallMessage("search_rooms", {});
  }

  // 2. Contact fallback intent
  if (norm.includes("liên hệ") || norm.includes("số điện thoại")) {
    if (contactResult) {
      return textMessage({ kind: "contact" });
    }
    return toolCallMessage("get_studio_contact", {});
  }

  // 3. Discovery / room recommendation intent
  if (searchedRooms) {
    return textMessage({ kind: "rooms" });
  }
  return toolCallMessage("search_rooms", {});
}

const server = http.createServer((req, res) => {
  if (req.method === "GET" && req.url === "/health") {
    res.writeHead(200, { "Content-Type": "application/json" });
    res.end(JSON.stringify({ status: "ok", mode: "mock" }));
    return;
  }

  if (req.method === "GET" && (req.url === "/v1/models" || req.url === "/models")) {
    res.writeHead(200, { "Content-Type": "application/json" });
    res.end(
      JSON.stringify({
        object: "list",
        data: [{ id: MODEL, object: "model", owned_by: "mock" }],
      })
    );
    return;
  }

  if (req.method === "POST" && (req.url === "/v1/chat/completions" || req.url === "/chat/completions")) {
    let raw = "";
    req.on("data", (chunk) => {
      raw += chunk;
    });
    req.on("end", () => {
      const parsed = parseJsonSafe(raw) || {};
      const payload = decideNextAction(parsed);
      res.writeHead(200, { "Content-Type": "application/json" });
      res.end(JSON.stringify(payload));
    });
    return;
  }

  res.writeHead(404, { "Content-Type": "application/json" });
  res.end(JSON.stringify({ error: "not_found" }));
});

server.listen(PORT, HOST, () => {
  console.log(`Mock LLM gateway listening on http://${HOST}:${PORT} (model=${MODEL})`);
});
