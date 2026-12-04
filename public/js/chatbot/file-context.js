/**
 * Bot-scoped conversation and attachment state.
 */
(function () {
  "use strict";

  const conversations = new Map();
  const defaults = () => ({ conversationUUID: null, isFreshSession: true,
    openaiResponseId: null, googleInteractionId: null, fileProvider: null, fileContext: null });

  function getConversation(config) {
    if (!config?.botId) return defaults();
    const key = `aipkit_chat_session:${config.botId}:${config.guestUUID || window.aipkit_guest_uuid || "guest"}`;
    if (!conversations.has(key)) {
      let saved;
      try { saved = JSON.parse(sessionStorage.getItem(key)); } catch { /* Storage may be disabled. */ }
      const values = defaults();
      if (saved && typeof saved.conversationUUID === "string" && saved.conversationUUID) {
        values.conversationUUID = saved.conversationUUID;
        values.isFreshSession = false;
        for (const field of ["openaiResponseId", "googleInteractionId"]) {
          if (typeof saved[field] === "string") values[field] = saved[field];
        }
      }
      const state = {};
      for (const field of Object.keys(values)) Object.defineProperty(state, field, {
        enumerable: true, get: () => values[field], set: value => {
          if (values[field] === value) return;
          values[field] = value;
          if (!["conversationUUID", "openaiResponseId", "googleInteractionId"].includes(field)) return;
          // File context already has conversation-scoped storage; don't duplicate it here.
          const { conversationUUID, openaiResponseId, googleInteractionId } = values;
          try { sessionStorage.setItem(key, JSON.stringify({ conversationUUID, openaiResponseId, googleInteractionId })); } catch { /* Keep working in memory. */ }
        },
      });
      conversations.set(key, state);
    }
    return conversations.get(key);
  }

  function resetConversation(config, id = null) {
    const state = getConversation(config);
    Object.assign(state, defaults(), { conversationUUID: id, isFreshSession: !id });
    clearFileContext(config);
    return state;
  }

  window.aipkit_chatUI_getConversation = getConversation;
  window.aipkit_chatUI_resetConversation = resetConversation;
  window.aipkit_regenerateConversationUUID = config => {
    const id = ([1e7] + -1e3 + -4e3 + -8e3 + -1e11).replace(/[018]/g, c =>
      (c ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (c / 4)))).toString(16));
    resetConversation(config, id).isFreshSession = true;
    return id;
  };

  // These legacy IDs have no bot owner. Never adopt them into a scoped session.
  try {
    const oldId = sessionStorage.getItem("aipkit_current_conversation_uuid");
    if (oldId) localStorage.removeItem(`aipkit_file_context_${oldId}`);
    for (const key of ["aipkit_current_conversation_uuid", "aipkit_current_openai_response_id",
      "aipkit_current_google_interaction_id", "aipkit_active_file_context_provider", "aipkit_active_file_context_data"]) sessionStorage.removeItem(key);
  } catch { /* Storage may be disabled. */ }

  const validateCollectionContext = (data) =>
    data.collection_name && data.file_upload_context_id;

  const validators = {
    OpenAI: (data) => data.vector_store_id,
    Pinecone: (data) => data.index_name && data.namespace,
    Qdrant: validateCollectionContext,
    Chroma: validateCollectionContext,
    Local: (data) => validateCollectionContext(data) && data.context_token,
    Claude: (data) => data.file_id,
    Google: (data) =>
      data.context_token &&
      Number.isFinite(Number(data.expires_at)) &&
      Number(data.expires_at) * 1000 > Date.now(),
  };

  function clearFileContext(config) {
    const state = getConversation(config);
    state.fileProvider = null;
    state.fileContext = null;
    document.dispatchEvent(new CustomEvent("aipkit:fileContextCleared", { detail: { botId: config.botId } }));
  }

  function setFileContext(fileContextData, config) {
    const state = getConversation(config);
    state.fileProvider = fileContextData.provider;
    state.fileContext = fileContextData;
  }

  function removeStoredFileContext(conversationUUID) {
    if (!conversationUUID) {
      return;
    }
    try {
      localStorage.removeItem(`aipkit_file_context_${conversationUUID}`);
    } catch (error) {
      console.error("AIPKit Chat: Could not remove stored file context:", error);
    }
  }

  function isValidFileContext(fileContextData) {
    if (!fileContextData || !fileContextData.provider) {
      return false;
    }
    const validator = validators[fileContextData.provider];
    return typeof validator === "function" && !!validator(fileContextData);
  }

  function restoreFileContextForConversation(conversationUUID, config, options = {}) {
    const invalidLogPrefix = options.invalidLogPrefix || "AIPKit Chat";
    const errorMessage =
      options.errorMessage ||
      "AIPKit Chat: Error loading file context from localStorage:";

    try {
      const storedFileContextJson = localStorage.getItem(
        `aipkit_file_context_${conversationUUID}`
      );
      if (!storedFileContextJson) {
        clearFileContext(config);
        return false;
      }

      const fileContextData = JSON.parse(storedFileContextJson);
      if (!isValidFileContext(fileContextData)) {
        console.warn(
          `${invalidLogPrefix}: Invalid file context data in localStorage for conv ${conversationUUID}. Clearing. Data:`,
          fileContextData
        );
        localStorage.removeItem(`aipkit_file_context_${conversationUUID}`);
        clearFileContext(config);
        return false;
      }

      setFileContext(fileContextData, config);
      document.dispatchEvent(
        new CustomEvent("aipkit:fileContextRestored", {
          detail: { ...fileContextData, botId: config.botId },
        })
      );
      return true;
    } catch (e) {
      console.error(errorMessage, e);
      clearFileContext(config);
      return false;
    }
  }

  window.aipkit_chatUI_clearFileContext = clearFileContext;
  window.aipkit_chatUI_setFileContext = setFileContext;
  window.aipkit_chatUI_removeStoredFileContext = removeStoredFileContext;
  window.aipkit_chatUI_isValidFileContext = isValidFileContext;
  window.aipkit_chatUI_restoreFileContextForConversation =
    restoreFileContextForConversation;
})();
